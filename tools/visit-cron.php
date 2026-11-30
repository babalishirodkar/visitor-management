<?php
// Windows Task Scheduler: run every 5 minutes with php.exe <project>\tools\visit-cron.php.
// Linux crontab: */5 * * * * /usr/bin/php /path/to/project/tools/visit-cron.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (($argc ?? 1) > 1) { fwrite(STDERR, "This script accepts no arguments.\n"); exit(1); }

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

function visitCronAudit(PDO $db, string $action, string $ref, string $reason): void
{
    $stmt = $db->prepare('INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (NULL, ?, ?, ?, ?, ?)');
    $stmt->execute(['Visit cron', 'system', $action, $ref, $reason]);
}

function visitCronTransition(string $current, string $target, string $ref): bool
{
    $check = validate_status_transition($current, $target, 'visit-cron');
    if (!$check['valid']) {
        error_log("Visit cron skipped {$ref}: {$check['message']}");
        return false;
    }
    return true;
}

function visitCronNoShows(PDO $db): int
{
    $ids = $db->query("SELECT a.id FROM appointments a
        WHERE a.status = 'Approved'
          AND (a.scheduled_date < CURDATE() OR (a.scheduled_date = CURDATE() AND EXISTS (
              SELECT 1 FROM gate_passes p WHERE p.appointment_id = a.id AND p.valid_until < NOW()
          )))
          AND NOT EXISTS (SELECT 1 FROM gate_passes p JOIN gate_logs l ON l.pass_id = p.id WHERE p.appointment_id = a.id)
        ORDER BY a.id")->fetchAll(PDO::FETCH_COLUMN);
    $count = 0;
    foreach ($ids as $id) {
        try {
            $db->beginTransaction();
            $stmt = $db->prepare('SELECT a.id, a.appointment_ref, a.status, a.scheduled_date, a.host_user_id, a.created_by, v.name AS visitor_name FROM appointments a JOIN visitors v ON v.id = a.visitor_id WHERE a.id = ? FOR UPDATE');
            $stmt->execute([(int)$id]);
            $appointment = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$appointment || $appointment['status'] !== 'Approved') { $db->rollBack(); continue; }

            $due = $db->prepare("SELECT (a.scheduled_date < CURDATE() OR (a.scheduled_date = CURDATE() AND EXISTS (
                    SELECT 1 FROM gate_passes p WHERE p.appointment_id = a.id AND p.valid_until < NOW()
                ))) AND NOT EXISTS (SELECT 1 FROM gate_passes p JOIN gate_logs l ON l.pass_id = p.id WHERE p.appointment_id = a.id) FROM appointments a WHERE a.id = ?");
            $due->execute([(int)$id]);
            if (!(int)$due->fetchColumn()) { $db->rollBack(); continue; }
            if (!visitCronTransition('Approved', 'No-show', $appointment['appointment_ref'])) { $db->rollBack(); continue; }

            $update = $db->prepare("UPDATE appointments SET status = 'No-show', updated_at = NOW() WHERE id = ? AND status = 'Approved'");
            $update->execute([(int)$id]);
            if ($update->rowCount() !== 1) { $db->rollBack(); continue; }
            $db->prepare("UPDATE gate_passes SET status = 'Expired' WHERE appointment_id = ? AND status = 'Active'")->execute([(int)$id]);
            visitCronAudit($db, 'No-show', (string)$appointment['appointment_ref'], 'Visitor did not check in before the pass expired.');
            $db->commit();

            $date = date('d M Y', strtotime((string)$appointment['scheduled_date']));
            $message = $appointment['visitor_name'] . ' (' . $appointment['appointment_ref'] . ') did not arrive for the visit scheduled on ' . $date . '.';
            $recipients = array_unique(array_filter([(int)$appointment['host_user_id'], (int)$appointment['created_by']]));
            foreach ($recipients as $userId) notify($userId, 'Visitor did not arrive', $message, page_url('appointments', 'add', ['id' => $appointment['appointment_ref'], 'ref' => $appointment['appointment_ref'], 'mode' => 'view']));
            $count++;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Visit cron no-show failed for appointment ' . (int)$id . ': ' . $e->getMessage());
        }
    }
    return $count;
}

function visitCronExpireApprovals(PDO $db): int
{
    $ids = $db->query("SELECT id FROM appointments WHERE status IN ('Pending approval', 'Info requested') AND scheduled_date < CURDATE() ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $count = 0;
    foreach ($ids as $id) {
        try {
            $db->beginTransaction();
            $stmt = $db->prepare('SELECT id, appointment_ref, status FROM appointments WHERE id = ? FOR UPDATE');
            $stmt->execute([(int)$id]);
            $appointment = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$appointment || !in_array($appointment['status'], ['Pending approval', 'Info requested'], true)) { $db->rollBack(); continue; }
            $due = $db->prepare('SELECT scheduled_date < CURDATE() FROM appointments WHERE id = ?');
            $due->execute([(int)$id]);
            if (!(int)$due->fetchColumn()) { $db->rollBack(); continue; }
            if (!visitCronTransition($appointment['status'], 'Expired', $appointment['appointment_ref'])) { $db->rollBack(); continue; }

            $update = $db->prepare("UPDATE appointments SET status = 'Expired', updated_at = NOW() WHERE id = ? AND status IN ('Pending approval', 'Info requested')");
            $update->execute([(int)$id]);
            if ($update->rowCount() !== 1) { $db->rollBack(); continue; }
            $approvalStmt = $db->prepare("SELECT id, level_no FROM approvals WHERE entity_type = 'appointments' AND entity_id = ? AND status IN ('Pending approval', 'Info requested') FOR UPDATE");
            $approvalStmt->execute([(int)$id]);
            $approvals = $approvalStmt->fetchAll(PDO::FETCH_ASSOC);
            $expiredComment = 'Expired before a decision was made.';
            foreach ($approvals as $approval) {
                $db->prepare("UPDATE approvals SET status = 'Rejected', comments = ?, action_taken_at = NOW() WHERE id = ?")->execute([$expiredComment, (int)$approval['id']]);
                $history = $db->prepare("INSERT INTO approval_history (approval_id, entity_type, entity_id, entity_ref, level_no, actor_id, actor_name, action, comment) VALUES (?, 'appointments', ?, ?, ?, NULL, 'Visit cron', 'Expired', ?)");
                $history->execute([(int)$approval['id'], (int)$id, $appointment['appointment_ref'], (int)$approval['level_no'], $expiredComment]);
            }
            $db->prepare("UPDATE gate_passes SET status = 'Cancelled' WHERE appointment_id = ? AND status NOT IN ('Cancelled', 'Revoked')")->execute([(int)$id]);
            visitCronAudit($db, 'Expired', (string)$appointment['appointment_ref'], $expiredComment);
            $db->commit();
            $count++;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Visit cron approval expiry failed for appointment ' . (int)$id . ': ' . $e->getMessage());
        }
    }
    return $count;
}

function visitCronComplete(PDO $db): int
{
    $ids = $db->query("SELECT id FROM appointments WHERE status = 'Checked out' AND scheduled_date < CURDATE() ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $count = 0;
    foreach ($ids as $id) {
        try {
            $db->beginTransaction();
            $stmt = $db->prepare('SELECT id, appointment_ref, status FROM appointments WHERE id = ? FOR UPDATE');
            $stmt->execute([(int)$id]);
            $appointment = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$appointment || $appointment['status'] !== 'Checked out') { $db->rollBack(); continue; }
            $due = $db->prepare('SELECT scheduled_date < CURDATE() FROM appointments WHERE id = ?');
            $due->execute([(int)$id]);
            if (!(int)$due->fetchColumn()) { $db->rollBack(); continue; }
            if (!visitCronTransition('Checked out', 'Completed', $appointment['appointment_ref'])) { $db->rollBack(); continue; }
            $update = $db->prepare("UPDATE appointments SET status = 'Completed', updated_at = NOW() WHERE id = ? AND status = 'Checked out'");
            $update->execute([(int)$id]);
            if ($update->rowCount() !== 1) { $db->rollBack(); continue; }
            visitCronAudit($db, 'Completed', (string)$appointment['appointment_ref'], 'Visit was checked out and its scheduled day has ended.');
            $db->commit();
            $count++;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Visit cron completion failed for appointment ' . (int)$id . ': ' . $e->getMessage());
        }
    }
    return $count;
}

function visitCronExpirePasses(PDO $db): int
{
    $ids = $db->query("SELECT p.id FROM gate_passes p WHERE p.status = 'Active' AND p.valid_until < NOW()
        AND NOT EXISTS (SELECT 1 FROM gate_logs l WHERE l.pass_id = p.id AND l.occupancy_status = 'Inside') ORDER BY p.id")->fetchAll(PDO::FETCH_COLUMN);
    $count = 0;
    foreach ($ids as $id) {
        try {
            $db->beginTransaction();
            $stmt = $db->prepare('SELECT id, pass_number, status, valid_until FROM gate_passes WHERE id = ? FOR UPDATE');
            $stmt->execute([(int)$id]);
            $pass = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$pass || $pass['status'] !== 'Active' || strtotime((string)$pass['valid_until']) >= time()) { $db->rollBack(); continue; }
            $inside = $db->prepare("SELECT id FROM gate_logs WHERE pass_id = ? AND occupancy_status = 'Inside' LIMIT 1");
            $inside->execute([(int)$id]);
            if ($inside->fetchColumn()) { $db->rollBack(); continue; }
            $update = $db->prepare("UPDATE gate_passes SET status = 'Expired' WHERE id = ? AND status = 'Active'");
            $update->execute([(int)$id]);
            if ($update->rowCount() !== 1) { $db->rollBack(); continue; }
            visitCronAudit($db, 'Pass expired', (string)$pass['pass_number'], 'Pass expired without an active check-in.');
            $db->commit();
            $count++;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Visit cron pass expiry failed for pass ID ' . (int)$id . ': ' . $e->getMessage());
        }
    }
    return $count;
}

function visitCronOverstayRecipients(PDO $db, array $row): array
{
    $recipients = [];
    if (!empty($row['host_user_id'])) $recipients[] = (int)$row['host_user_id'];
    $security = $db->prepare("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE u.is_active = 1 AND r.role_key = 'security' AND (u.site_id = ? OR u.site_id IS NULL)");
    $security->execute([(int)$row['pass_site_id']]);
    return array_values(array_unique(array_merge($recipients, array_map('intval', $security->fetchAll(PDO::FETCH_COLUMN)))));
}

function visitCronOverstayAlerts(PDO $db): array
{
    $grace = max(0, (int)OVERSTAY_GRACE_MIN);
    $reminder = max(1, (int)OVERSTAY_REMINDER_MIN);
    $stmt = $db->query("SELECT l.id FROM gate_logs l JOIN gate_passes p ON p.id = l.pass_id
        WHERE l.occupancy_status = 'Inside' AND p.valid_until < DATE_SUB(NOW(), INTERVAL {$grace} MINUTE)
          AND (l.overstay_notified_at IS NULL OR (l.overstay_notified_at <= DATE_SUB(NOW(), INTERVAL {$reminder} MINUTE) AND l.overstay_reminded_at IS NULL))
        ORDER BY l.id");
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $alerts = 0;
    $reminders = 0;
    foreach ($ids as $id) {
        try {
            $db->beginTransaction();
            $lock = $db->prepare("SELECT l.id, l.site_id, l.occupancy_status, l.overstay_notified_at, l.overstay_reminded_at, p.pass_number, p.host_user_id, p.site_id AS pass_site_id, p.valid_until, v.name AS visitor_name
                FROM gate_logs l JOIN gate_passes p ON p.id = l.pass_id LEFT JOIN visitors v ON v.id = p.visitor_id WHERE l.id = ? FOR UPDATE");
            $lock->execute([(int)$id]);
            $row = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['occupancy_status'] !== 'Inside' || strtotime((string)$row['valid_until']) >= time() - ($grace * 60)) { $db->rollBack(); continue; }

            $isFirstAlert = empty($row['overstay_notified_at']);
            if ($isFirstAlert) {
                $update = $db->prepare("UPDATE gate_logs SET overstay_notified_at = NOW() WHERE id = ? AND occupancy_status = 'Inside' AND overstay_notified_at IS NULL");
                $update->execute([(int)$id]);
                if ($update->rowCount() !== 1) { $db->rollBack(); continue; }
                visitCronAudit($db, 'Overstay alert', (string)$row['pass_number'], 'Visitor remains inside after the pass expiry grace period.');
            } else {
                if (strtotime((string)$row['overstay_notified_at']) > time() - ($reminder * 60) || !empty($row['overstay_reminded_at'])) { $db->rollBack(); continue; }
                $update = $db->prepare("UPDATE gate_logs SET overstay_reminded_at = NOW() WHERE id = ? AND occupancy_status = 'Inside' AND overstay_notified_at <= DATE_SUB(NOW(), INTERVAL {$reminder} MINUTE) AND overstay_reminded_at IS NULL");
                $update->execute([(int)$id]);
                if ($update->rowCount() !== 1) { $db->rollBack(); continue; }
            }
            $db->commit();

            $visitor = (string)($row['visitor_name'] ?: 'Visitor');
            $title = $isFirstAlert ? 'Visitor overstay' : 'Visitor overstay - still inside';
            $message = $visitor . ' (' . $row['pass_number'] . ') is still inside; the pass expired at ' . date('H:i', strtotime((string)$row['valid_until'])) . '.';
            foreach (visitCronOverstayRecipients($db, $row) as $userId) notify($userId, $title, $message, page_url('gate', 'list'));
            if ($isFirstAlert) $alerts++; else $reminders++;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Visit cron overstay alert failed for gate log ' . (int)$id . ': ' . $e->getMessage());
        }
    }
    return ['alerts' => $alerts, 'reminders' => $reminders];
}

$db = get_db();
$noShows = $expiredApprovals = $completed = $expiredPasses = $overstayAlerts = $overstayReminders = 0;
try {
    $noShows = visitCronNoShows($db);
    $expiredApprovals = visitCronExpireApprovals($db);
    $completed = visitCronComplete($db);
    $expiredPasses = visitCronExpirePasses($db);
    $overstay = visitCronOverstayAlerts($db);
    $overstayAlerts = $overstay['alerts'];
    $overstayReminders = $overstay['reminders'];
} catch (Throwable $e) {
    error_log('Visit cron run failed: ' . $e->getMessage());
}

echo "No-shows: {$noShows}; expired approvals: {$expiredApprovals}; completed: {$completed}; passes expired: {$expiredPasses}; overstay alerts: {$overstayAlerts}; reminders: {$overstayReminders}" . PHP_EOL;
exit(0);

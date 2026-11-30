<?php
/**
 * Contractor & Temporary Workforce Helper
 *
 * Provides schema self-healing, eligibility checks, ID hashing, and status computation.
 */

if (!defined('CONFIG_LOADED')) {
    require_once __DIR__ . '/../config.php';
}

/**
 * Ensure database schema for contractors module (idempotent).
 */
function contractor_ensure_schema(PDO $db): void
{
    static $ensured = false;
    if ($ensured) return;

    try {
        // 1. contractors table columns
        $cCols = $db->query("SHOW COLUMNS FROM `contractors`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('address', $cCols, true)) {
            $db->exec("ALTER TABLE `contractors` ADD COLUMN `address` TEXT NULL AFTER `email`");
        }
        if (!in_array('status', $cCols, true)) {
            $db->exec("ALTER TABLE `contractors` ADD COLUMN `status` ENUM('Active','Suspended') NOT NULL DEFAULT 'Active' AFTER `total_workers`");
        }
        if (!in_array('suspended_reason', $cCols, true)) {
            $db->exec("ALTER TABLE `contractors` ADD COLUMN `suspended_reason` VARCHAR(255) NULL AFTER `status`");
        }
        if (!in_array('suspended_by', $cCols, true)) {
            $db->exec("ALTER TABLE `contractors` ADD COLUMN `suspended_by` INT UNSIGNED NULL AFTER `suspended_reason`");
        }
        if (!in_array('suspended_at', $cCols, true)) {
            $db->exec("ALTER TABLE `contractors` ADD COLUMN `suspended_at` DATETIME NULL AFTER `suspended_by`");
        }

        // 2. contractor_work_orders table columns & backfill
        $woCols = $db->query("SHOW COLUMNS FROM `contractor_work_orders`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('shift', $woCols, true)) {
            $db->exec("ALTER TABLE `contractor_work_orders` ADD COLUMN `shift` VARCHAR(50) NULL AFTER `dept_id`");
        }
        if (!in_array('allowed_areas', $woCols, true)) {
            $db->exec("ALTER TABLE `contractor_work_orders` ADD COLUMN `allowed_areas` TEXT NULL AFTER `shift`");
        }
        if (!in_array('status', $woCols, true)) {
            $db->exec("ALTER TABLE `contractor_work_orders` ADD COLUMN `status` ENUM('Draft','Pending authorisation','Authorised','Rejected','Suspended','Closed') NOT NULL DEFAULT 'Draft' AFTER `induction_status`");
            // Backfill existing rows to 'Authorised'
            $db->exec("UPDATE `contractor_work_orders` SET `status` = 'Authorised' WHERE `status` = 'Draft'");
        }

        // 3. contractor_workers table columns
        $wCols = $db->query("SHOW COLUMNS FROM `contractor_workers`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('phone', $wCols, true)) {
            $db->exec("ALTER TABLE `contractor_workers` ADD COLUMN `phone` VARCHAR(30) NULL AFTER `worker_name`");
        }
        if (!in_array('photo_url', $wCols, true)) {
            $db->exec("ALTER TABLE `contractor_workers` ADD COLUMN `photo_url` VARCHAR(255) NULL AFTER `phone`");
        }
        if (!in_array('id_type', $wCols, true)) {
            $db->exec("ALTER TABLE `contractor_workers` ADD COLUMN `id_type` ENUM('Aadhaar','PAN','Driving licence','Voter ID','Other') NOT NULL DEFAULT 'Aadhaar' AFTER `photo_url`");
        }
        if (!in_array('id_hash', $wCols, true)) {
            $db->exec("ALTER TABLE `contractor_workers` ADD COLUMN `id_hash` CHAR(64) NULL AFTER `id_proof_masked`");
            $db->exec("ALTER TABLE `contractor_workers` ADD INDEX `idx_worker_id_hash` (`id_hash`)");
        }
        if (!in_array('blood_group', $wCols, true)) {
            $db->exec("ALTER TABLE `contractor_workers` ADD COLUMN `blood_group` VARCHAR(10) NULL AFTER `medical_valid_until`");
        }
        if (!in_array('emergency_contact', $wCols, true)) {
            $db->exec("ALTER TABLE `contractor_workers` ADD COLUMN `emergency_contact` VARCHAR(100) NULL AFTER `blood_group`");
        }
        if (!in_array('block_reason', $wCols, true)) {
            $db->exec("ALTER TABLE `contractor_workers` ADD COLUMN `block_reason` VARCHAR(255) NULL AFTER `status`");
        }
        if (!in_array('blocked_by', $wCols, true)) {
            $db->exec("ALTER TABLE `contractor_workers` ADD COLUMN `blocked_by` INT UNSIGNED NULL AFTER `block_reason`");
        }
        if (!in_array('blocked_at', $wCols, true)) {
            $db->exec("ALTER TABLE `contractor_workers` ADD COLUMN `blocked_at` DATETIME NULL AFTER `blocked_by`");
        }

        // 4. contractor_documents table
        $db->exec("CREATE TABLE IF NOT EXISTS `contractor_documents` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `contractor_id` INT UNSIGNED NOT NULL,
            `work_order_id` INT UNSIGNED DEFAULT NULL,
            `doc_type` ENUM('Insurance','Licence','Work order','Other') NOT NULL,
            `file_url` VARCHAR(255) NOT NULL,
            `valid_until` DATE DEFAULT NULL,
            `uploaded_by` INT UNSIGNED DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_cdoc_contractor` (`contractor_id`),
            KEY `idx_cdoc_wo` (`work_order_id`),
            CONSTRAINT `fk_cdoc_contractor` FOREIGN KEY (`contractor_id`) REFERENCES `contractors` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_cdoc_wo` FOREIGN KEY (`work_order_id`) REFERENCES `contractor_work_orders` (`id`) ON DELETE SET NULL,
            CONSTRAINT `fk_cdoc_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB");

        // 5. contractor_worker_cards table
        $db->exec("CREATE TABLE IF NOT EXISTS `contractor_worker_cards` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `card_no` VARCHAR(50) UNIQUE NOT NULL,
            `worker_id` INT UNSIGNED NOT NULL,
            `work_order_id` INT UNSIGNED NOT NULL,
            `valid_from` DATE NOT NULL,
            `valid_until` DATE NOT NULL,
            `status` ENUM('Active','Suspended','Revoked','Expired') NOT NULL DEFAULT 'Active',
            `qr_payload` VARCHAR(100) NOT NULL,
            `print_count` INT NOT NULL DEFAULT 0,
            `issued_by` INT UNSIGNED DEFAULT NULL,
            `issued_at` DATETIME DEFAULT NULL,
            `revoked_reason` VARCHAR(255) DEFAULT NULL,
            `replaced_by_card_id` INT UNSIGNED DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_cwcard_worker` (`worker_id`),
            KEY `idx_cwcard_wo` (`work_order_id`),
            KEY `idx_cwcard_status` (`status`),
            CONSTRAINT `fk_cwcard_worker` FOREIGN KEY (`worker_id`) REFERENCES `contractor_workers` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_cwcard_wo` FOREIGN KEY (`work_order_id`) REFERENCES `contractor_work_orders` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_cwcard_issuer` FOREIGN KEY (`issued_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB");

        // 6. contractor_gate_events table
        $db->exec("CREATE TABLE IF NOT EXISTS `contractor_gate_events` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `worker_id` INT UNSIGNED NOT NULL,
            `card_id` INT UNSIGNED DEFAULT NULL,
            `event_type` ENUM('Entry','Exit','Refused','Exception') NOT NULL,
            `gate_id` INT UNSIGNED DEFAULT NULL,
            `guard_user_id` INT UNSIGNED DEFAULT NULL,
            `guard_name` VARCHAR(100) DEFAULT NULL,
            `vehicle_number` VARCHAR(50) DEFAULT NULL,
            `reasons` TEXT DEFAULT NULL,
            `remarks` TEXT DEFAULT NULL,
            `exception_by` INT UNSIGNED DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_cgate_worker` (`worker_id`),
            KEY `idx_cgate_created` (`created_at`),
            KEY `idx_cgate_event` (`event_type`),
            CONSTRAINT `fk_cgate_worker` FOREIGN KEY (`worker_id`) REFERENCES `contractor_workers` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_cgate_card` FOREIGN KEY (`card_id`) REFERENCES `contractor_worker_cards` (`id`) ON DELETE SET NULL,
            CONSTRAINT `fk_cgate_gate` FOREIGN KEY (`gate_id`) REFERENCES `gates` (`id`) ON DELETE SET NULL,
            CONSTRAINT `fk_cgate_guard` FOREIGN KEY (`guard_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
            CONSTRAINT `fk_cgate_exc` FOREIGN KEY (`exception_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB");

        // 7. Seed role permissions for 'contractors' module
        // super_admin full; org_admin V,C,E,X,A,P; contractor_mgr V,C,E,X; ehs V,A; security V,C; auditor V,P
        $rolesMap = $db->query("SELECT role_key, id FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);
        $specs = [
            'super_admin'    => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1, 'A'=>1, 'P'=>1],
            'org_admin'      => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1, 'A'=>1, 'P'=>1],
            'contractor_mgr' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1, 'A'=>0, 'P'=>0],
            'ehs'            => ['V'=>1, 'C'=>0, 'E'=>0, 'X'=>0, 'A'=>1, 'P'=>0],
            'security'       => ['V'=>1, 'C'=>1, 'E'=>0, 'X'=>0, 'A'=>0, 'P'=>0],
            'auditor'        => ['V'=>1, 'C'=>0, 'E'=>0, 'X'=>0, 'A'=>0, 'P'=>1],
        ];
        $stmtPerm = $db->prepare("INSERT INTO role_permissions 
            (role_id, module_key, can_view, can_create, can_edit, can_approve, can_cancel, can_export)
            VALUES (?, 'contractors', ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            can_view = VALUES(can_view), can_create = VALUES(can_create), can_edit = VALUES(can_edit),
            can_approve = VALUES(can_approve), can_cancel = VALUES(can_cancel), can_export = VALUES(can_export)");
        foreach ($specs as $rKey => $p) {
            if (!isset($rolesMap[$rKey])) continue;
            $stmtPerm->execute([(int)$rolesMap[$rKey], $p['V'], $p['C'], $p['E'], $p['A'], $p['X'], $p['P']]);
        }

        // 8. Ensure upload directories exist with .htaccess protection
        $dirs = [
            __DIR__ . '/../uploads/contractors',
            __DIR__ . '/../uploads/contractor-photos',
        ];
        foreach ($dirs as $d) {
            if (!is_dir($d)) {
                @mkdir($d, 0755, true);
            }
            $ht = $d . '/.htaccess';
            if (!file_exists($ht)) {
                @file_put_contents($ht, "Options -Indexes\n<FilesMatch \"\.(php|php5|php7|php8|phtml|pl|py|cgi|sh)$\">\nOrder Deny,Allow\nDeny from all\n</FilesMatch>\n");
            }
        }

    } catch (Throwable $e) {
        error_log("contractor_ensure_schema error: " . $e->getMessage());
    }

    $ensured = true;
}

/**
 * Hash normalized ID number with application secret for duplicate detection.
 */
function contractor_id_hash(?string $rawId): string
{
    $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$rawId));
    if ($clean === '') return '';
    $secret = defined('APP_SECRET') ? APP_SECRET : 'gatedesk_contractor_secret_salt_2026';
    return hash('sha256', $clean . '|' . $secret);
}

/**
 * Mask ID number, e.g. "Aadhaar ••• 4410" or "PAN ••• 123F".
 */
function contractor_mask_id(?string $idType, ?string $rawId): string
{
    $type = $idType ?: 'ID';
    $clean = trim((string)$rawId);
    if ($clean === '') return '—';
    $len = strlen($clean);
    if ($len <= 4) {
        return "{$type} {$clean}";
    }
    $last4 = substr($clean, -4);
    return "{$type} ••• {$last4}";
}

/**
 * Compute document status badge text: 'Valid', 'Expiring in N days', 'Expired'
 */
function compute_contractor_doc_status(?string $validUntil): array
{
    if (empty($validUntil) || $validUntil === '0000-00-00') {
        return ['status' => 'No expiry', 'badge' => 'Valid', 'days' => null];
    }
    $today = new DateTime('today');
    $exp = new DateTime($validUntil);
    $diff = (int)$today->diff($exp)->format('%r%a');

    if ($diff < 0) {
        return ['status' => 'Expired', 'badge' => 'Expired', 'days' => $diff];
    }
    if ($diff <= 30) {
        return ['status' => "Expiring in {$diff} days", 'badge' => "Expiring in {$diff} days", 'days' => $diff];
    }
    return ['status' => 'Valid', 'badge' => 'Valid', 'days' => $diff];
}

/**
 * Comprehensive worker card eligibility check.
 * 
 * Rules:
 * 1. Work order must be Authorised and in date (valid_to >= today).
 * 2. Contractor company must be Active.
 * 3. Photo must exist on file.
 * 4. ID details (masked and hash) must exist.
 * 5. Medical must be valid (medical_valid_until >= today).
 * 6. Safety induction must be 'Passed' and valid (valid_until >= today).
 * 7. Worker must not be Blocked.
 */
function contractor_worker_eligibility(PDO $db, int $workerId): array
{
    $stmt = $db->prepare("SELECT 
            w.*,
            c.company_name, c.status AS company_status,
            wo.work_order_no, wo.project_name, wo.status AS wo_status, wo.valid_from AS wo_from, wo.valid_to AS wo_to, wo.allowed_areas
        FROM contractor_workers w
        JOIN contractors c ON w.contractor_id = c.id
        LEFT JOIN contractor_work_orders wo ON w.work_order_id = wo.id
        WHERE w.id = ? LIMIT 1");
    $stmt->execute([$workerId]);
    $w = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$w) {
        return [
            'eligible' => false,
            'checks'   => [
                ['name' => 'Record exists', 'ok' => false, 'reason' => 'Worker record not found in system', 'hint' => 'Check worker ID.']
            ],
            'failing_reasons' => ['Worker record not found in system.']
        ];
    }

    $today = date('Y-m-d');
    $checks = [];
    $failing = [];

    // 1. Contractor status
    $isCoActive = ($w['company_status'] === 'Active');
    $checks[] = [
        'name'   => 'Contractor Active',
        'ok'     => $isCoActive,
        'reason' => $isCoActive ? "Company {$w['company_name']} is Active" : "Company {$w['company_name']} is Suspended",
        'hint'   => $isCoActive ? '' : 'Activate the contractor company in Companies tab.'
    ];
    if (!$isCoActive) $failing[] = "Contractor company {$w['company_name']} is Suspended.";

    // 2. Work order authorisation & validity
    $hasWo = !empty($w['work_order_id']) && !empty($w['work_order_no']);
    $woAuthorised = $hasWo && ($w['wo_status'] === 'Authorised');
    $woInDate = $hasWo && (!empty($w['wo_to']) && $w['wo_to'] >= $today);
    $woOk = $hasWo && $woAuthorised && $woInDate;

    $woReason = "Work order {$w['work_order_no']} is Authorised (valid until " . date('d M Y', strtotime($w['wo_to'] ?? '')) . ")";
    $woHint = '';
    if (!$hasWo) {
        $woReason = 'No work order assigned to this worker.';
        $woHint = 'Assign an active work order in Edit Worker.';
    } elseif (!$woAuthorised) {
        $woReason = "Work order {$w['work_order_no']} status is '{$w['wo_status']}' (requires Authorised).";
        $woHint = 'Request and complete work order authorisation.';
    } elseif (!$woInDate) {
        $woReason = "Work order {$w['work_order_no']} expired on " . date('d M Y', strtotime($w['wo_to']));
        $woHint = 'Extend work order validity or assign a new work order.';
    }
    $checks[] = [
        'name'   => 'Work Order Authorised & Valid',
        'ok'     => $woOk,
        'reason' => $woReason,
        'hint'   => $woHint
    ];
    if (!$woOk) $failing[] = $woReason;

    // 3. Worker Block status
    $isBlocked = ($w['status'] === 'Blocked');
    $checks[] = [
        'name'   => 'Worker Clear (Not Blocked)',
        'ok'     => !$isBlocked,
        'reason' => $isBlocked ? "Worker is Blocked: " . ($w['block_reason'] ?: 'Security restriction') : 'Worker status is clear',
        'hint'   => $isBlocked ? 'Security or Contractor Manager must unblock the worker.' : ''
    ];
    if ($isBlocked) $failing[] = "Worker is Blocked ({$w['block_reason']}).";

    // 4. Photo exists
    $hasPhoto = !empty($w['photo_url']) && file_exists(__DIR__ . '/../' . ltrim($w['photo_url'], '/'));
    $checks[] = [
        'name'   => 'Worker Photo On File',
        'ok'     => $hasPhoto,
        'reason' => $hasPhoto ? 'Photo verified' : 'Worker photo is missing on file',
        'hint'   => $hasPhoto ? '' : 'Upload a passport-size worker photo.'
    ];
    if (!$hasPhoto) $failing[] = 'Worker photo is missing on file.';

    // 5. ID details exist
    $hasId = !empty($w['id_proof_masked']) && $w['id_proof_masked'] !== '—';
    $checks[] = [
        'name'   => 'Government ID Details',
        'ok'     => $hasId,
        'reason' => $hasId ? "ID verified ({$w['id_proof_masked']})" : 'Government ID details missing',
        'hint'   => $hasId ? '' : 'Enter valid Aadhaar, PAN or other ID proof in Edit Worker.'
    ];
    if (!$hasId) $failing[] = 'Government ID details missing.';

    // 6. Medical validity
    $medValid = !empty($w['medical_valid_until']) && $w['medical_valid_until'] >= $today;
    $medReason = $medValid ? "Medical fitness valid until " . date('d M Y', strtotime($w['medical_valid_until'])) : (empty($w['medical_valid_until']) ? 'Medical certificate date missing' : 'Medical certificate expired on ' . date('d M Y', strtotime($w['medical_valid_until'])));
    $checks[] = [
        'name'   => 'Medical Fitness Valid',
        'ok'     => $medValid,
        'reason' => $medReason,
        'hint'   => $medValid ? '' : 'Submit updated medical fitness certificate and record validity date.'
    ];
    if (!$medValid) $failing[] = $medReason;

    // 7. Safety Induction Passed & Valid
    $stmtInd = $db->prepare("SELECT * FROM safety_inductions 
        WHERE entity_type = 'contractor_worker' AND entity_id = ? AND status = 'Passed' AND valid_until >= ? 
        ORDER BY valid_until DESC, id DESC LIMIT 1");
    $stmtInd->execute([$workerId, $today]);
    $induction = $stmtInd->fetch(PDO::FETCH_ASSOC);
    $hasInduction = !empty($induction);

    $indReason = $hasInduction ? "Safety induction Passed (valid until " . date('d M Y', strtotime($induction['valid_until'])) . ")" : 'Safety induction not completed or has expired';
    $checks[] = [
        'name'   => 'Safety Induction Passed & In Date',
        'ok'     => $hasInduction,
        'reason' => $indReason,
        'hint'   => $hasInduction ? '' : 'Conduct EHS safety induction and record it on the worker detail page.'
    ];
    if (!$hasInduction) $failing[] = $indReason;

    $isEligible = empty($failing);

    // Compute maximum possible card validity = min(work order end date, medical expiry)
    $maxCardValidity = null;
    if ($woInDate && $medValid) {
        $maxCardValidity = min($w['wo_to'], $w['medical_valid_until']);
    }

    return [
        'eligible'          => $isEligible,
        'worker_id'         => (int)$w['id'],
        'worker_name'       => $w['worker_name'],
        'company_name'      => $w['company_name'],
        'work_order_id'     => (int)($w['work_order_id'] ?? 0),
        'work_order_no'     => $w['work_order_no'] ?? '',
        'max_card_validity' => $maxCardValidity,
        'checks'            => $checks,
        'failing_reasons'   => $failing,
    ];
}


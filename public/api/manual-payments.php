<?php
/**
 * Manual payment submissions with proof upload + approval workflow.
 *
 * GET  ?action=list&status=approved|pending|rejected|all
 * GET  ?action=approvals   — all rows in reviewer scope (pending/approved/rejected)
 * POST multipart create    — amount, optional fields + proof file
 * POST ?action=approve&id= — approve (manager/admin/super_admin per rules)
 * POST ?action=reject&id=  — reject with optional review_notes
 * GET  ?action=invoice&id= — invoice PDF for an approved payment (inline)
 * POST ?action=send_invoice&id= {force?} — email (or re-email) one payment's invoice
 * GET  ?action=invoice_status[&candidate_id=] — approved payments whose invoice is not emailed yet
 * POST ?action=send_invoices {candidate_id?, limit?, exclude_ids?} — email a batch of those
 */
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/lib/PaymentCandidates.php';
require_once __DIR__ . '/lib/ManualPaymentInvoice.php';
cors();

$db = (new Database())->getConnection();
$tokenData = verifyToken();
// Organizations → Features: refuse when this module is switched off for the org.
syncpediaRequireOrgFeature($db, $tokenData, ['payment_records', 'payments']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = trim((string) ($_GET['action'] ?? ''));
$userId = trim((string) ($tokenData['user_id'] ?? ''));
$role = syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? ''));
$orgId = resolveCreatorOrgId($db, $tokenData);

manualPaymentsEnsureSchema($db);
paymentCandidatesEnsureSchema($db);
manualPaymentInvoiceEnsureSchema($db);

if ($method === 'GET' && ($action === '' || $action === 'list')) {
    $status = strtolower(trim((string) ($_GET['status'] ?? 'approved')));
    if (!in_array($status, ['approved', 'pending', 'rejected', 'all'], true)) {
        $status = 'approved';
    }
    $scope = manualPaymentsListScope($db, $tokenData);
    $where = '1=1' . $scope['sql'];
    $params = $scope['params'];
    if ($status !== 'all') {
        $where .= ' AND mp.status = ?';
        $params[] = $status;
    }
    $sql = "
        SELECT mp.*,
            u.full_name AS submitted_by_name,
            u.email AS submitted_by_email,
            u.referral_code AS submitted_by_referral,
            u.role AS submitted_by_role,
            rv.full_name AS reviewed_by_name
        FROM manual_payments mp
        LEFT JOIN users u ON u.id = mp.submitted_by
        LEFT JOIN users rv ON rv.id = mp.reviewed_by
        WHERE {$where}
        ORDER BY mp.created_at DESC
        LIMIT 500
    ";
    $st = $db->prepare($sql);
    $st->execute($params);
    respond(['data' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
}

if ($method === 'GET' && $action === 'approvals') {
    if (!manualPaymentsIsApproverRole($role)) {
        respond(['error' => 'Forbidden'], 403);
    }
    $rows = manualPaymentsFetchAllForApprover($db, $tokenData);
    respond(['data' => $rows]);
}

if ($method === 'POST' && ($action === '' || $action === 'create')) {
    // Super admin does not use manual entry on Payment Records.
    if ($role === 'super_admin') {
        respond(['error' => 'Super admin cannot submit manual payments from Payment Records'], 403);
    }
    if ($userId === '') {
        respond(['error' => 'Unauthorized'], 401);
    }

    $ct = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    $multipart = stripos($ct, 'multipart/form-data') !== false;
    $input = $multipart ? $_POST : getInput();

    $amount = (float) ($input['amount'] ?? 0);
    if ($amount <= 0) {
        respond(['error' => 'Amount must be greater than zero'], 400);
    }

    $customerName = trim((string) ($input['customer_name'] ?? ''));
    $customerEmail = trim((string) ($input['customer_email'] ?? ''));
    $customerPhone = trim((string) ($input['customer_phone'] ?? ''));
    $paymentMethod = trim((string) ($input['payment_method'] ?? ''));
    $paidAt = trim((string) ($input['paid_at'] ?? ''));

    if ($customerName === '') {
        respond(['error' => 'Customer name is required'], 400);
    }
    if ($customerEmail === '') {
        respond(['error' => 'Customer email is required'], 400);
    }
    if ($customerPhone === '') {
        respond(['error' => 'Customer phone is required'], 400);
    }
    if ($paidAt === '') {
        respond(['error' => 'Paid on date is required'], 400);
    }
    if ($paymentMethod === '') {
        respond(['error' => 'Payment mode is required'], 400);
    }

    if ($orgId === null || $orgId === '') {
        respond(['error' => 'Organization context is required'], 400);
    }

    $candidateIdInput = trim((string) ($input['candidate_id'] ?? ''));
    $pitchPriceRaw = $input['pitch_price'] ?? null;
    $pitchPrice = $pitchPriceRaw !== null && $pitchPriceRaw !== ''
        ? (float) $pitchPriceRaw
        : null;
    $leadId = trim((string) ($input['lead_id'] ?? ''));

    // Serialize candidate resolution AND the installment-number insert that follows for this
    // exact customer identity, so two concurrent manual-payment submissions can never both
    // create a candidate for the same new customer, and can never both compute the same next
    // installment_number. Never reconnects the DB connection while holding this lock.
    $paymentDupLocks = paymentCandidatesAcquireLock(
        $db,
        (string) $orgId,
        $userId,
        $customerEmail,
        $customerPhone,
        $candidateIdInput !== '' ? $candidateIdInput : null,
    );
    if ($paymentDupLocks === null) {
        respond(['error' => 'Busy processing a similar submission, please retry in a few seconds.'], 503);
    }
    try {
        try {
            $resolved = paymentCandidatesResolveForPayment(
                $db,
                (string) $orgId,
                $userId,
                $customerName,
                $customerEmail,
                $customerPhone,
                $pitchPrice,
                $candidateIdInput !== '' ? $candidateIdInput : null,
                $leadId !== '' ? $leadId : null,
            );
        } catch (InvalidArgumentException $e) {
            respond(['error' => $e->getMessage()], 400);
        }

        $candidateId = $resolved['id'];
        $installmentNumber = $resolved['installment_number'];

        $proofPath = null;
        if ($multipart) {
            foreach (['proof', 'file', 'image', 'attachment'] as $fk) {
                if (!empty($_FILES[$fk]) && is_array($_FILES[$fk])) {
                    $proofPath = savePaymentProofUpload($_FILES[$fk]);
                    if ($proofPath) {
                        break;
                    }
                }
            }
        }
        if ($proofPath === null || $proofPath === '') {
            respond(['error' => 'Payment proof image is required'], 400);
        }

        // Admin / org: auto-approve into payment records. Others: pending approval.
        $needsApproval = !in_array($role, ['admin', 'org'], true);
        $status = $needsApproval ? 'pending' : 'approved';
        $reviewedBy = $needsApproval ? null : $userId;
        $reviewedAt = $needsApproval ? null : date('Y-m-d H:i:s');

        $id = generateUUID();
        $st = $db->prepare("
            INSERT INTO manual_payments (
                id, org_id, submitted_by, amount, currency, payment_method,
                customer_name, customer_email, customer_phone, paid_at, notes, proof_path,
                status, reviewed_by, reviewed_at, candidate_id, installment_number
            ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ");
        $st->execute([
            $id,
            $orgId,
            $userId,
            round($amount, 2),
            strtoupper(trim((string) ($input['currency'] ?? 'INR'))) ?: 'INR',
            $paymentMethod,
            $customerName,
            $customerEmail,
            $customerPhone,
            $paidAt,
            null,
            $proofPath,
            $status,
            $reviewedBy,
            $reviewedAt,
            $candidateId,
            $installmentNumber,
        ]);

        syncpediaAuditLog($db, $tokenData, 'created', 'payment', (string) $id, 'Recorded ₹' . number_format((float) $amount, 2) . ' ' . $paymentMethod . ' payment for ' . $customerName . ($needsApproval ? ' (pending approval)' : ' (approved)'));
        // Auto-approved (admin / org): email the student their invoice now.
        $invoice = $needsApproval ? null : manualPaymentInvoiceSend($db, (string) $id);
        $row = manualPaymentsFetchById($db, $id);
        respond([
            'data' => $row,
            'invoice' => $invoice,
            'message' => $needsApproval
                ? 'Submitted for approval'
                : 'Payment added to records' . manualPaymentsInvoiceNote($invoice),
        ], 201);
    } finally {
        paymentCandidatesReleaseLock($db, $paymentDupLocks);
    }
}

if ($method === 'POST' && in_array($action, ['approve', 'reject'], true)) {
    $id = trim((string) ($_GET['id'] ?? ''));
    if ($id === '') {
        $body = getInput();
        $id = trim((string) ($body['id'] ?? ''));
    }
    if ($id === '') {
        respond(['error' => 'id is required'], 400);
    }
    $row = manualPaymentsFetchById($db, $id);
    if (!$row) {
        respond(['error' => 'Not found'], 404);
    }
    if (($row['status'] ?? '') !== 'pending') {
        respond(['error' => 'Only pending payments can be reviewed'], 400);
    }
    if (!manualPaymentsCanApprove($db, $tokenData, $row)) {
        respond(['error' => 'You cannot approve this payment'], 403);
    }

    $body = getInput();
    $notes = trim((string) ($body['review_notes'] ?? ''));
    $newStatus = $action === 'approve' ? 'approved' : 'rejected';
    $st = $db->prepare("
        UPDATE manual_payments
        SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_notes = ?
        WHERE id = ? AND status = 'pending'
    ");
    $st->execute([
        $newStatus,
        $userId,
        $notes !== '' ? $notes : null,
        $id,
    ]);
    if ($st->rowCount() < 1) {
        respond(['error' => 'Payment was already reviewed'], 409);
    }
    syncpediaAuditLog($db, $tokenData, $newStatus, 'payment', (string) $id, ($newStatus === 'approved' ? 'Approved' : 'Rejected') . ' ₹' . number_format((float) ($row['amount'] ?? 0), 2) . ' payment for ' . (string) ($row['customer_name'] ?? '') . ($notes !== '' ? ' — ' . $notes : ''));
    // Approved: email the student the invoice (with paid so far + remaining balance).
    // A failed email never undoes the approval; it can be re-sent from the candidate page.
    $invoice = $newStatus === 'approved' ? manualPaymentInvoiceSend($db, $id) : null;
    respond([
        'data' => manualPaymentsFetchById($db, $id),
        'invoice' => $invoice,
        'message' => $newStatus === 'approved'
            ? 'Payment approved' . manualPaymentsInvoiceNote($invoice)
            : 'Payment rejected',
    ]);
}

if ($method === 'GET' && $action === 'invoice') {
    $id = trim((string) ($_GET['id'] ?? ''));
    $row = $id !== '' ? manualPaymentsFetchVisible($db, $tokenData, $id) : null;
    if (!$row) {
        respond(['error' => 'Not found'], 404);
    }
    if ((string) ($row['status'] ?? '') !== 'approved') {
        respond(['error' => 'Only approved payments have an invoice'], 400);
    }
    manualPaymentInvoiceStream($db, $row);
}

if ($method === 'POST' && $action === 'send_invoice') {
    if (!manualPaymentsIsApproverRole($role)) {
        respond(['error' => 'Forbidden'], 403);
    }
    $body = getInput();
    $id = trim((string) ($_GET['id'] ?? ($body['id'] ?? '')));
    $row = $id !== '' ? manualPaymentsFetchVisible($db, $tokenData, $id) : null;
    if (!$row) {
        respond(['error' => 'Not found'], 404);
    }
    $res = manualPaymentInvoiceSend($db, $id, !empty($body['force']));
    if (empty($res['ok'])) {
        respond(['error' => (string) ($res['error'] ?? 'Invoice email failed'), 'invoice' => $res], 400);
    }
    if (empty($res['skipped'])) {
        syncpediaAuditLog($db, $tokenData, 'updated', 'payment', $id, 'Emailed invoice to ' . (string) ($res['email'] ?? ''));
    }
    respond([
        'invoice' => $res,
        'message' => empty($res['skipped'])
            ? 'Invoice emailed to ' . (string) ($res['email'] ?? 'the student')
            : 'Invoice was already emailed',
    ]);
}

if ($action === 'invoice_status' || $action === 'send_invoices') {
    if (!manualPaymentsIsApproverRole($role)) {
        respond(['error' => 'Forbidden'], 403);
    }
    if ($role === 'super_admin' && trim((string) ($_GET['org_id'] ?? '')) === '') {
        respond(['error' => 'Pick an organization first'], 400);
    }
    $body = $method === 'POST' ? getInput() : [];
    $scope = manualPaymentsListScope($db, $tokenData);
    $where = "mp.status = 'approved' AND mp.invoice_sent_at IS NULL" . $scope['sql'];
    $params = $scope['params'];
    $candidateFilter = trim((string) ($_GET['candidate_id'] ?? ($body['candidate_id'] ?? '')));
    if ($candidateFilter !== '') {
        $where .= ' AND mp.candidate_id = ?';
        $params[] = $candidateFilter;
    }

    if ($method === 'GET' && $action === 'invoice_status') {
        $st = $db->prepare("SELECT COUNT(*) AS n, COUNT(DISTINCT COALESCE(mp.candidate_id, LOWER(mp.customer_email))) AS students
            FROM manual_payments mp WHERE {$where}");
        $st->execute($params);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        respond(['data' => ['unsent' => (int) ($r['n'] ?? 0), 'students' => (int) ($r['students'] ?? 0)]]);
    }

    if ($method === 'POST' && $action === 'send_invoices') {
        @set_time_limit(180);
        $limit = max(1, min(10, (int) ($body['limit'] ?? 5)));
        $exclude = [];
        foreach ((is_array($body['exclude_ids'] ?? null) ? $body['exclude_ids'] : []) as $v) {
            $v = trim((string) $v);
            if ($v !== '') {
                $exclude[] = $v;
            }
        }
        $exclude = array_slice(array_values(array_unique($exclude)), 0, 500);
        $notIn = static fn (int $n): string => $n > 0 ? ' AND mp.id NOT IN (' . implode(',', array_fill(0, $n, '?')) . ')' : '';

        $st = $db->prepare("SELECT mp.id FROM manual_payments mp WHERE {$where}" . $notIn(count($exclude))
            . " ORDER BY COALESCE(mp.paid_at, mp.created_at) ASC, mp.installment_number ASC LIMIT {$limit}");
        $st->execute(array_merge($params, $exclude));
        $ids = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $sent = 0;
        $failed = [];
        foreach ($ids as $pid) {
            $res = manualPaymentInvoiceSend($db, (string) $pid);
            if (!empty($res['ok']) && empty($res['skipped'])) {
                $sent++;
            } elseif (empty($res['ok'])) {
                $failed[] = ['id' => (string) $pid, 'error' => (string) ($res['error'] ?? 'Failed')];
            }
        }
        if ($sent > 0) {
            syncpediaAuditLog($db, $tokenData, 'updated', 'payment', null, 'Emailed ' . $sent . ' past payment invoice(s)');
        }
        $skip = array_merge($exclude, array_column($failed, 'id'));
        $left = $db->prepare("SELECT COUNT(*) FROM manual_payments mp WHERE {$where}" . $notIn(count($skip)));
        $left->execute(array_merge($params, $skip));
        respond(['data' => [
            'sent' => $sent,
            'failed' => $failed,
            'remaining' => (int) $left->fetchColumn(),
        ]]);
    }
}

if ($method === 'DELETE' && $action === 'delete') {
    $id = trim((string) ($_GET['id'] ?? ''));
    if ($id === '') {
        respond(['error' => 'id is required'], 400);
    }
    if (!in_array($role, ['admin', 'super_admin'], true)) {
        respond(['error' => 'Only admin/super_admin can delete approved records'], 403);
    }
    $row = manualPaymentsFetchById($db, $id);
    if (!$row) {
        respond(['error' => 'Not found'], 404);
    }
    if ((string) ($row['status'] ?? '') !== 'approved') {
        respond(['error' => 'Only approved records can be deleted'], 400);
    }
    if ($role !== 'super_admin') {
        $callerOrg = resolveCreatorOrgId($db, $tokenData);
        $rowOrg = trim((string) ($row['org_id'] ?? ''));
        if ($callerOrg === null || $callerOrg === '' || ($rowOrg !== '' && $rowOrg !== $callerOrg)) {
            respond(['error' => 'Forbidden'], 403);
        }
    }
    $st = $db->prepare('DELETE FROM manual_payments WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    if ($st->rowCount() < 1) {
        respond(['error' => 'Delete failed'], 400);
    }
    deletePaymentProofIfExists((string) ($row['proof_path'] ?? ''));
    syncpediaAuditLog($db, $tokenData, 'deleted', 'payment', (string) $id, 'Deleted ₹' . number_format((float) ($row['amount'] ?? 0), 2) . ' payment record for ' . (string) ($row['customer_name'] ?? ''));
    respond(['message' => 'Payment record deleted']);
}

respond(['error' => 'Not found'], 404);

// ─── helpers ───────────────────────────────────────────────────────────────

function manualPaymentsEnsureSchema(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS manual_payments (
              id CHAR(36) NOT NULL,
              org_id CHAR(36) DEFAULT NULL,
              submitted_by CHAR(36) NOT NULL,
              amount DECIMAL(12,2) NOT NULL,
              currency VARCHAR(3) NOT NULL DEFAULT 'INR',
              payment_method VARCHAR(80) DEFAULT NULL,
              customer_name VARCHAR(200) DEFAULT NULL,
              customer_email VARCHAR(255) DEFAULT NULL,
              customer_phone VARCHAR(40) DEFAULT NULL,
              paid_at DATE DEFAULT NULL,
              notes TEXT DEFAULT NULL,
              proof_path VARCHAR(500) DEFAULT NULL,
              status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
              reviewed_by CHAR(36) DEFAULT NULL,
              reviewed_at DATETIME DEFAULT NULL,
              review_notes TEXT DEFAULT NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              INDEX idx_mp_org (org_id),
              INDEX idx_mp_submitted (submitted_by),
              INDEX idx_mp_status (status),
              INDEX idx_mp_org_status (org_id, status),
              INDEX idx_mp_paid_at (paid_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        error_log('manual_payments ensureSchema: ' . $e->getMessage());
    }
}

function manualPaymentsIsApproverRole(string $role): bool
{
    return in_array($role, ['super_admin', 'admin', 'org', 'manager', 'operational_manager'], true);
}

/**
 * Visibility for list:
 * - admin/org/super_admin(org): org
 * - manager: self + downline
 * - L1 / others: self only
 *
 * @return array{sql: string, params: array}
 */
function manualPaymentsListScope(PDO $db, array $tokenData): array
{
    $role = syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? ''));
    $userId = trim((string) ($tokenData['user_id'] ?? ''));
    if ($role === 'super_admin') {
        $qOrg = trim((string) ($_GET['org_id'] ?? ''));
        if ($qOrg !== '') {
            return ['sql' => ' AND mp.org_id = ?', 'params' => [$qOrg]];
        }
        return ['sql' => '', 'params' => []];
    }
    $orgId = resolveCreatorOrgId($db, $tokenData);

    if ($role === 'super_admin' && ($orgId === null || $orgId === '')) {
        return ['sql' => '', 'params' => []];
    }
    if (in_array($role, ['admin', 'org', 'super_admin', 'operational_manager'], true) && $orgId) {
        return ['sql' => ' AND mp.org_id = ?', 'params' => [$orgId]];
    }
    if ($role === 'manager') {
        $visible = hierarchyGetVisibleUserIds($db, $tokenData);
        if (empty($visible)) {
            $visible = $userId !== '' ? [$userId] : ['__none__'];
        }
        $in = implode(',', array_fill(0, count($visible), '?'));
        $sql = " AND mp.submitted_by IN ({$in})";
        $params = array_values($visible);
        if ($orgId) {
            $sql .= ' AND (mp.org_id = ? OR mp.org_id IS NULL)';
            $params[] = $orgId;
        }
        return ['sql' => $sql, 'params' => $params];
    }
    // L1 and everyone else: own submissions only
    return ['sql' => ' AND mp.submitted_by = ?', 'params' => [$userId !== '' ? $userId : '__none__']];
}

/** " · invoice emailed to x" / " · invoice not emailed: y" for API messages. */
function manualPaymentsInvoiceNote(?array $invoice): string
{
    if (!is_array($invoice)) {
        return '';
    }
    if (!empty($invoice['ok']) && empty($invoice['skipped'])) {
        return ' · invoice emailed to ' . (string) ($invoice['email'] ?? 'the student');
    }
    if (empty($invoice['ok'])) {
        return ' · invoice not emailed: ' . (string) ($invoice['error'] ?? 'unknown error');
    }
    return '';
}

/** One payment row, only when it is inside the caller's Payment Records scope. */
function manualPaymentsFetchVisible(PDO $db, array $tokenData, string $id): ?array
{
    $scope = manualPaymentsListScope($db, $tokenData);
    $st = $db->prepare('SELECT mp.id FROM manual_payments mp WHERE mp.id = ?' . $scope['sql'] . ' LIMIT 1');
    $st->execute(array_merge([$id], $scope['params']));
    if (!$st->fetchColumn()) {
        return null;
    }
    return manualPaymentsFetchById($db, $id);
}

function manualPaymentsFetchById(PDO $db, string $id): ?array
{
    $st = $db->prepare("
        SELECT mp.*,
            u.full_name AS submitted_by_name,
            u.email AS submitted_by_email,
            u.referral_code AS submitted_by_referral,
            u.role AS submitted_by_role,
            rv.full_name AS reviewed_by_name
        FROM manual_payments mp
        LEFT JOIN users u ON u.id = mp.submitted_by
        LEFT JOIN users rv ON rv.id = mp.reviewed_by
        WHERE mp.id = ?
        LIMIT 1
    ");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function manualPaymentsCanApprove(PDO $db, array $tokenData, array $row): bool
{
    $role = syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? ''));
    $userId = trim((string) ($tokenData['user_id'] ?? ''));
    $submitterId = trim((string) ($row['submitted_by'] ?? ''));
    if ($userId === '' || $submitterId === '' || $submitterId === $userId) {
        return false;
    }

    $callerOrg = resolveCreatorOrgId($db, $tokenData);
    $rowOrg = trim((string) ($row['org_id'] ?? ''));
    if ($role !== 'super_admin') {
        if ($callerOrg === null || $callerOrg === '' || ($rowOrg !== '' && $rowOrg !== $callerOrg)) {
            return false;
        }
    }

    $submitterRole = syncpediaNormalizeRoleKey((string) ($row['submitted_by_role'] ?? ''));
    if ($submitterRole === '') {
        try {
            $st = $db->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
            $st->execute([$submitterId]);
            $submitterRole = syncpediaNormalizeRoleKey((string) ($st->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $submitterRole = '';
        }
    }

    // Manager submissions need admin/org/super_admin only.
    if ($submitterRole === 'manager') {
        return in_array($role, ['admin', 'org', 'super_admin'], true);
    }

    // L1 (and similar): assigned manager (downline) OR admin/org/super_admin/operational manager (org-wide).
    if (in_array($role, ['admin', 'org', 'super_admin', 'operational_manager'], true)) {
        return true;
    }
    if ($role === 'manager') {
        $visible = hierarchyGetVisibleUserIds($db, $tokenData);
        return in_array($submitterId, $visible, true);
    }
    return false;
}

function manualPaymentsFetchPendingForApprover(PDO $db, array $tokenData): array
{
    $role = syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? ''));
    $orgId = resolveCreatorOrgId($db, $tokenData);
    $where = "mp.status = 'pending'";
    $params = [];

    if ($role === 'super_admin' && ($orgId === null || $orgId === '')) {
        // all pending
    } elseif (in_array($role, ['admin', 'org', 'super_admin', 'operational_manager'], true) && $orgId) {
        $where .= ' AND mp.org_id = ?';
        $params[] = $orgId;
    } elseif ($role === 'manager') {
        $visible = hierarchyGetVisibleUserIds($db, $tokenData);
        $userId = trim((string) ($tokenData['user_id'] ?? ''));
        // Exclude self; only downline L1 pending (not other managers).
        $visible = array_values(array_filter($visible, static function ($id) use ($userId) {
            return (string) $id !== $userId;
        }));
        if (empty($visible)) {
            return [];
        }
        $in = implode(',', array_fill(0, count($visible), '?'));
        $where .= " AND mp.submitted_by IN ({$in})";
        $params = array_merge($params, $visible);
        if ($orgId) {
            $where .= ' AND (mp.org_id = ? OR mp.org_id IS NULL)';
            $params[] = $orgId;
        }
    } else {
        return [];
    }

    $sql = "
        SELECT mp.*,
            u.full_name AS submitted_by_name,
            u.email AS submitted_by_email,
            u.referral_code AS submitted_by_referral,
            u.role AS submitted_by_role
        FROM manual_payments mp
        LEFT JOIN users u ON u.id = mp.submitted_by
        WHERE {$where}
        ORDER BY mp.created_at ASC
        LIMIT 500
    ";
    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // Managers must not see other managers' pending submissions.
    if ($role === 'manager') {
        $rows = array_values(array_filter($rows, static function ($r) {
            $sr = syncpediaNormalizeRoleKey((string) ($r['submitted_by_role'] ?? ''));
            return $sr !== 'manager' && $sr !== 'admin' && $sr !== 'org' && $sr !== 'super_admin';
        }));
    }

    // Tell the UI which pending rows this reviewer may approve/reject (same rule the approve action enforces).
    foreach ($rows as &$r) {
        $r['can_review'] = (string) ($r['status'] ?? '') === 'pending'
            ? manualPaymentsCanApprove($db, $tokenData, $r)
            : false;
    }
    unset($r);

    return $rows;
}

function manualPaymentsFetchAllForApprover(PDO $db, array $tokenData): array
{
    $role = syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? ''));
    $orgId = resolveCreatorOrgId($db, $tokenData);
    $where = '1=1';
    $params = [];

    if ($role === 'super_admin' && ($orgId === null || $orgId === '')) {
        // all
    } elseif (in_array($role, ['admin', 'org', 'super_admin', 'operational_manager'], true) && $orgId) {
        $where .= ' AND mp.org_id = ?';
        $params[] = $orgId;
    } elseif ($role === 'manager') {
        $visible = hierarchyGetVisibleUserIds($db, $tokenData);
        if (empty($visible)) {
            return [];
        }
        $in = implode(',', array_fill(0, count($visible), '?'));
        $where .= " AND mp.submitted_by IN ({$in})";
        $params = array_merge($params, $visible);
        if ($orgId) {
            $where .= ' AND (mp.org_id = ? OR mp.org_id IS NULL)';
            $params[] = $orgId;
        }
    } else {
        return [];
    }

    $sql = "
        SELECT mp.*,
            u.full_name AS submitted_by_name,
            u.email AS submitted_by_email,
            u.referral_code AS submitted_by_referral,
            u.role AS submitted_by_role,
            rv.full_name AS reviewed_by_name
        FROM manual_payments mp
        LEFT JOIN users u ON u.id = mp.submitted_by
        LEFT JOIN users rv ON rv.id = mp.reviewed_by
        WHERE {$where}
        ORDER BY mp.created_at DESC
        LIMIT 500
    ";
    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

    if ($role === 'manager') {
        $rows = array_values(array_filter($rows, static function ($r) {
            $sr = syncpediaNormalizeRoleKey((string) ($r['submitted_by_role'] ?? ''));
            return $sr !== 'manager' && $sr !== 'admin' && $sr !== 'org' && $sr !== 'super_admin';
        }));
    }

    // Tell the UI which pending rows this reviewer may approve/reject (same rule the approve action enforces).
    foreach ($rows as &$r) {
        $r['can_review'] = (string) ($r['status'] ?? '') === 'pending'
            ? manualPaymentsCanApprove($db, $tokenData, $r)
            : false;
    }
    unset($r);

    return $rows;
}

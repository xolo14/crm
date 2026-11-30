<?php
// Direct HTTP access blocked (nginx may ignore .htaccess)
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string)$_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) { http_response_code(403); header('Content-Type: text/plain; charset=UTF-8'); echo 'Forbidden'; exit; }
/**
 * Per-rep payment candidates (pitch price + installments). Org-scoped; never match across users.
 */

/**
 * Acquire a MySQL named lock serializing concurrent paymentCandidatesResolveForPayment() calls
 * (+ the manual_payments insert that follows) for the SAME customer identity, so two concurrent
 * manual-payment submissions can never both find-no-candidate and create two rows for one
 * person, and can never both compute the same next installment_number.
 *
 * Scope matches paymentCandidatesFindExisting()'s own lookup exactly: (org_id, owner_user_id,
 * normalized email/phone) — two different reps ARE allowed separate candidate rows for the same
 * customer by design, so owner_user_id is part of the key, not just org_id.
 *
 * When $candidateId is supplied (caller picked an existing candidate explicitly, possibly with
 * blank email/phone fields), lock by that id instead — otherwise a submission with blank contact
 * fields would compute an empty key and acquire no lock at all.
 *
 * Never reconnects the PDO connection — acquisition, the resolve/insert work, and release must
 * all happen on the exact same connection, since MySQL named locks are session-scoped.
 *
 * @return list<string>|null Acquired lock names, or null if any needed lock could not be
 *                            acquired in time — caller MUST NOT proceed unlocked in that case.
 */
function paymentCandidatesAcquireLock(
    PDO $db,
    string $orgId,
    string $ownerUserId,
    string $email,
    string $phone,
    ?string $candidateId,
    int $timeoutSeconds = 5,
): ?array {
    $orgId = trim($orgId);
    $wanted = [];
    if ($candidateId !== null && trim($candidateId) !== '') {
        $wanted[] = 'payment_candidate_id:' . substr(sha1($orgId . '|' . trim($candidateId)), 0, 40);
    } else {
        $ownerUserId = trim($ownerUserId);
        $emailNorm = paymentCandidatesNormEmail($email);
        $phoneNorm = paymentCandidatesNormPhone($phone);
        if ($emailNorm !== '') {
            $wanted[] = 'payment_candidate_email:' . substr(sha1($orgId . '|' . $ownerUserId . '|' . $emailNorm), 0, 40);
        }
        if ($phoneNorm !== '') {
            $wanted[] = 'payment_candidate_phone:' . substr(sha1($orgId . '|' . $ownerUserId . '|' . $phoneNorm), 0, 40);
        }
    }
    if ($wanted === []) {
        return [];
    }
    sort($wanted); // fixed global order — avoids lock-ordering deadlocks

    $acquired = [];
    foreach ($wanted as $lockName) {
        try {
            $st = $db->prepare('SELECT GET_LOCK(?, ?)');
            $st->execute([$lockName, $timeoutSeconds]);
            $got = (int) $st->fetchColumn();
            $st->closeCursor();
        } catch (Throwable $e) {
            error_log('[paymentCandidatesAcquireLock] ' . $e->getMessage());
            $got = 0;
        }
        if ($got !== 1) {
            paymentCandidatesReleaseLock($db, $acquired);
            return null;
        }
        $acquired[] = $lockName;
    }
    return $acquired;
}

/** @param list<string> $lockNames */
function paymentCandidatesReleaseLock(PDO $db, array $lockNames): void
{
    foreach (array_reverse($lockNames) as $lockName) {
        try {
            $st = $db->prepare('SELECT RELEASE_LOCK(?)');
            $st->execute([$lockName]);
            $st->closeCursor();
        } catch (Throwable $e) {
            error_log('[paymentCandidatesReleaseLock] ' . $e->getMessage());
        }
    }
}

function paymentCandidatesEnsureSchema(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS payment_candidates (
              id CHAR(36) NOT NULL,
              org_id CHAR(36) NOT NULL,
              owner_user_id CHAR(36) NOT NULL,
              customer_name VARCHAR(200) NOT NULL,
              customer_email VARCHAR(255) DEFAULT NULL,
              customer_phone VARCHAR(40) DEFAULT NULL,
              phone_norm VARCHAR(20) DEFAULT NULL,
              email_norm VARCHAR(255) DEFAULT NULL,
              pitch_price DECIMAL(12,2) NOT NULL DEFAULT 0,
              lead_id CHAR(36) DEFAULT NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              INDEX idx_pc_org_owner (org_id, owner_user_id),
              INDEX idx_pc_owner_phone (org_id, owner_user_id, phone_norm),
              INDEX idx_pc_owner_email (org_id, owner_user_id, email_norm)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        error_log('[payment_candidates] create table: ' . $e->getMessage());
    }

    foreach ([
        'manual_payments' => ['candidate_id' => 'CHAR(36) DEFAULT NULL', 'installment_number' => 'INT DEFAULT NULL'],
        'payment_links' => ['candidate_id' => 'CHAR(36) DEFAULT NULL'],
    ] as $table => $cols) {
        foreach ($cols as $col => $def) {
            try {
                if (!syncpediaColumnExists($db, $table, $col)) {
                    $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}");
                }
            } catch (Throwable $e) {
                error_log("[payment_candidates] alter {$table}.{$col}: " . $e->getMessage());
            }
        }
    }

    // One row per Razorpay payment (full or partial) against a candidate.
    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS payment_candidate_link_payments (
              id CHAR(36) NOT NULL,
              candidate_id CHAR(36) NOT NULL,
              razorpay_payment_link_id VARCHAR(64) NOT NULL,
              razorpay_payment_id VARCHAR(64) DEFAULT NULL,
              amount_paise BIGINT NOT NULL DEFAULT 0,
              paid_at TIMESTAMP NULL DEFAULT NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              UNIQUE KEY uq_pclp_payment (razorpay_payment_id),
              INDEX idx_pclp_candidate (candidate_id),
              INDEX idx_pclp_link (razorpay_payment_link_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        error_log('[payment_candidates] create link_payments: ' . $e->getMessage());
    }
}

function paymentCandidatesNormPhone(string $phone): string
{
    $d = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($d) > 10) {
        $d = substr($d, -10);
    }
    return $d;
}

function paymentCandidatesNormEmail(string $email): string
{
    return strtolower(trim($email));
}

/**
 * Find candidate for this org + owner only (never cross users).
 */
function paymentCandidatesFindExisting(
    PDO $db,
    string $orgId,
    string $ownerUserId,
    string $email,
    string $phone,
): ?array {
    $orgId = trim($orgId);
    $ownerUserId = trim($ownerUserId);
    if ($orgId === '' || $ownerUserId === '') {
        return null;
    }
    $phoneNorm = paymentCandidatesNormPhone($phone);
    $emailNorm = paymentCandidatesNormEmail($email);
    if ($phoneNorm === '' && $emailNorm === '') {
        return null;
    }

    if ($phoneNorm !== '') {
        $st = $db->prepare(
            'SELECT * FROM payment_candidates
             WHERE org_id = ? AND owner_user_id = ? AND phone_norm = ?
             LIMIT 1'
        );
        $st->execute([$orgId, $ownerUserId, $phoneNorm]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }
    if ($emailNorm !== '') {
        $st = $db->prepare(
            'SELECT * FROM payment_candidates
             WHERE org_id = ? AND owner_user_id = ? AND email_norm = ?
             LIMIT 1'
        );
        $st->execute([$orgId, $ownerUserId, $emailNorm]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }
    return null;
}

/**
 * @return array{id: string, row: array, installment_number: int, is_new: bool}
 */
function paymentCandidatesResolveForPayment(
    PDO $db,
    string $orgId,
    string $ownerUserId,
    string $customerName,
    string $customerEmail,
    string $customerPhone,
    ?float $pitchPrice = null,
    ?string $candidateId = null,
    ?string $leadId = null,
): array {
    paymentCandidatesEnsureSchema($db);
    $orgId = trim($orgId);
    $ownerUserId = trim($ownerUserId);
    if ($orgId === '' || $ownerUserId === '') {
        throw new InvalidArgumentException('Organization context required');
    }

    $existing = null;
    if ($candidateId !== null && trim($candidateId) !== '') {
        $st = $db->prepare(
            'SELECT * FROM payment_candidates WHERE id = ? AND org_id = ? AND owner_user_id = ? LIMIT 1'
        );
        $st->execute([trim($candidateId), $orgId, $ownerUserId]);
        $existing = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$existing) {
        $existing = paymentCandidatesFindExisting(
            $db,
            $orgId,
            $ownerUserId,
            $customerEmail,
            $customerPhone,
        );
    }

    $isNew = false;
    if ($existing) {
        $id = (string) $existing['id'];
        if ($pitchPrice !== null && $pitchPrice > 0) {
            $curPitch = (float) ($existing['pitch_price'] ?? 0);
            if ($pitchPrice > $curPitch + 0.001) {
                $db->prepare('UPDATE payment_candidates SET pitch_price = ? WHERE id = ?')
                    ->execute([round($pitchPrice, 2), $id]);
                $existing['pitch_price'] = round($pitchPrice, 2);
            }
        }
        if ($leadId && empty($existing['lead_id'])) {
            $db->prepare('UPDATE payment_candidates SET lead_id = ? WHERE id = ?')
                ->execute([$leadId, $id]);
        }
        paymentCandidatesSyncPitchFromLinks($db, $id);
        $st = $db->prepare('SELECT * FROM payment_candidates WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $existing = $st->fetch(PDO::FETCH_ASSOC) ?: $existing;
    } else {
        if ($pitchPrice === null || $pitchPrice <= 0) {
            throw new InvalidArgumentException('Pitch price is required for a new candidate');
        }
        $id = generateUUID();
        $phoneNorm = paymentCandidatesNormPhone($customerPhone);
        $emailNorm = paymentCandidatesNormEmail($customerEmail);
        $db->prepare(
            'INSERT INTO payment_candidates
             (id, org_id, owner_user_id, customer_name, customer_email, customer_phone,
              phone_norm, email_norm, pitch_price, lead_id)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $id,
            $orgId,
            $ownerUserId,
            trim($customerName),
            trim($customerEmail) ?: null,
            trim($customerPhone) ?: null,
            $phoneNorm !== '' ? $phoneNorm : null,
            $emailNorm !== '' ? $emailNorm : null,
            round($pitchPrice, 2),
            $leadId ?: null,
        ]);
        $st = $db->prepare('SELECT * FROM payment_candidates WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $existing = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $isNew = true;
    }

    $inst = paymentCandidatesNextInstallmentNumber($db, (string) $existing['id']);
    return [
        'id' => (string) $existing['id'],
        'row' => $existing,
        'installment_number' => $inst,
        'is_new' => $isNew,
    ];
}

function paymentCandidatesLinkPaymentCount(PDO $db, string $candidateId): int
{
    try {
        $st = $db->prepare(
            'SELECT COUNT(*) FROM payment_candidate_link_payments lp
             WHERE lp.candidate_id = ?
               AND (
                 lp.razorpay_payment_id NOT LIKE \'delta:%\'
                 OR NOT EXISTS (
                   SELECT 1 FROM payment_candidate_link_payments x
                   WHERE x.candidate_id = lp.candidate_id
                     AND x.razorpay_payment_link_id = lp.razorpay_payment_link_id
                     AND x.razorpay_payment_id NOT LIKE \'delta:%\'
                 )
               )'
        );
        $st->execute([$candidateId]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Razorpay collected for a candidate (rupees).
 * Ignores legacy delta: placeholder rows when real Razorpay payment ids exist for the same link.
 * Never exceeds SUM(payment_links.amount_paid) for that candidate.
 *
 * @return array{paid: float, count: int}
 */
function paymentCandidatesSumLinkPaidRupees(PDO $db, string $candidateId, ?int $fromUnix = null, ?int $toUnix = null): array
{
    $empty = ['paid' => 0.0, 'count' => 0];
    $candidateId = trim($candidateId);
    if ($candidateId === '') {
        return $empty;
    }

    $periodSql = '';
    $periodParams = [];
    if ($fromUnix !== null || $toUnix !== null) {
        $from = $fromUnix ?? 0;
        $to = $toUnix ?? PHP_INT_MAX;
        $periodSql = ' AND UNIX_TIMESTAMP(COALESCE(lp.paid_at, lp.created_at)) >= ? AND UNIX_TIMESTAMP(COALESCE(lp.paid_at, lp.created_at)) <= ?';
        $periodParams = [$from, $to];
    }

    $installments = 0.0;
    $count = 0;
    try {
        $st = $db->prepare(
            'SELECT COALESCE(SUM(lp.amount_paise), 0) AS s, COUNT(*) AS c
             FROM payment_candidate_link_payments lp
             WHERE lp.candidate_id = ?' . $periodSql . '
               AND (
                 lp.razorpay_payment_id NOT LIKE \'delta:%\'
                 OR NOT EXISTS (
                   SELECT 1 FROM payment_candidate_link_payments x
                   WHERE x.candidate_id = lp.candidate_id
                     AND x.razorpay_payment_link_id = lp.razorpay_payment_link_id
                     AND x.razorpay_payment_id NOT LIKE \'delta:%\'
                 )
               )'
        );
        $st->execute(array_merge([$candidateId], $periodParams));
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $installments = round((float) ($row['s'] ?? 0) / 100, 2);
        $count = (int) ($row['c'] ?? 0);
    } catch (Throwable $e) {
        $installments = 0.0;
        $count = 0;
    }

    $linkPaidCap = 0.0;
    if (syncpediaColumnExists($db, 'payment_links', 'candidate_id')) {
        try {
            $cap = $db->prepare(
                'SELECT COALESCE(SUM(amount_paid), 0) FROM payment_links
                 WHERE candidate_id = ? AND amount_paid > 0'
            );
            $cap->execute([$candidateId]);
            $linkPaidCap = round((float) ($cap->fetchColumn() ?: 0) / 100, 2);
        } catch (Throwable $e) {
            $linkPaidCap = 0.0;
        }
    }

    if ($installments <= 0 && $linkPaidCap > 0 && $fromUnix === null && $toUnix === null) {
        return ['paid' => $linkPaidCap, 'count' => max(1, $count)];
    }
    if ($linkPaidCap > 0 && $installments > $linkPaidCap) {
        return ['paid' => $linkPaidCap, 'count' => $count];
    }
    return ['paid' => $installments, 'count' => $count];
}

function paymentCandidatesNextInstallmentNumber(PDO $db, string $candidateId): int
{
    $st = $db->prepare(
        "SELECT COUNT(*) FROM manual_payments
         WHERE candidate_id = ? AND status IN ('approved','pending')"
    );
    $st->execute([$candidateId]);
    $manualCount = (int) $st->fetchColumn();
    $linkCount = paymentCandidatesLinkPaymentCount($db, $candidateId);

    return $manualCount + $linkCount + 1;
}

/**
 * Record one Razorpay payment (partial or full) as a candidate installment.
 * Idempotent by razorpay_payment_id when present.
 *
 * @param array<string, mixed>|null $paymentEntity
 */
function paymentCandidatesRecordLinkPayment(
    PDO $db,
    string $candidateId,
    string $razorpayLinkId,
    int $amountPaise,
    ?array $paymentEntity = null,
    ?string $paidAt = null,
): bool {
    $candidateId = trim($candidateId);
    $razorpayLinkId = trim($razorpayLinkId);
    if ($candidateId === '' || $razorpayLinkId === '' || $amountPaise <= 0) {
        return false;
    }
    paymentCandidatesEnsureSchema($db);

    $paymentId = '';
    if (is_array($paymentEntity)) {
        $paymentId = trim((string) ($paymentEntity['id'] ?? ''));
        if ($amountPaise <= 0) {
            $amountPaise = (int) ($paymentEntity['amount'] ?? 0);
        }
        if ($paidAt === null && !empty($paymentEntity['created_at'])) {
            $paidAt = date('Y-m-d H:i:s', (int) $paymentEntity['created_at']);
        }
    }
    if ($amountPaise <= 0) {
        return false;
    }

    // Fallback idempotency key when Razorpay payment id is missing.
    if ($paymentId === '') {
        $paymentId = 'delta:' . $razorpayLinkId . ':' . $amountPaise . ':' . ($paidAt ?: date('Y-m-d'));
    }

    try {
        $chk = $db->prepare(
            'SELECT id FROM payment_candidate_link_payments WHERE razorpay_payment_id = ? LIMIT 1'
        );
        $chk->execute([$paymentId]);
        if ($chk->fetchColumn()) {
            return false;
        }

        $id = generateUUID();
        $db->prepare(
            'INSERT INTO payment_candidate_link_payments
             (id, candidate_id, razorpay_payment_link_id, razorpay_payment_id, amount_paise, paid_at)
             VALUES (?,?,?,?,?,?)'
        )->execute([
            $id,
            $candidateId,
            $razorpayLinkId,
            $paymentId,
            $amountPaise,
            $paidAt,
        ]);
        // Real Razorpay ids replace the legacy full-amount delta: placeholder for this link.
        if (strpos($paymentId, 'delta:') !== 0) {
            try {
                $db->prepare(
                    "DELETE FROM payment_candidate_link_payments
                     WHERE candidate_id = ? AND razorpay_payment_link_id = ? AND razorpay_payment_id LIKE 'delta:%'"
                )->execute([$candidateId, $razorpayLinkId]);
            } catch (Throwable $ignored) {
            }
        }
        return true;
    } catch (Throwable $e) {
        error_log('[payment_candidates] record link payment: ' . $e->getMessage());
        return false;
    }
}

/**
 * After payment_links.amount_paid changes, record the delta installment for the linked candidate.
 *
 * @param array<string, mixed>|null $paymentEntity
 */
function paymentCandidatesSyncLinkPaidDelta(
    PDO $db,
    array $linkRow,
    int $previousAmountPaid,
    int $newAmountPaid,
    ?array $paymentEntity = null,
): void {
    $candidateId = trim((string) ($linkRow['candidate_id'] ?? ''));
    $plinkId = trim((string) ($linkRow['razorpay_payment_link_id'] ?? ''));
    if ($candidateId === '' || $plinkId === '') {
        return;
    }
    $delta = $newAmountPaid - max(0, $previousAmountPaid);
    if ($delta <= 0 && is_array($paymentEntity)) {
        $delta = (int) ($paymentEntity['amount'] ?? 0);
    }
    if ($delta <= 0) {
        return;
    }
    paymentCandidatesRecordLinkPayment($db, $candidateId, $plinkId, $delta, $paymentEntity);
}

/** Sum of payment link totals (amount, not amount_paid) linked to this candidate, in rupees. */
function paymentCandidatesSumLinkTotalsRupees(PDO $db, string $candidateId): float
{
    if (!syncpediaColumnExists($db, 'payment_links', 'candidate_id')) {
        return 0.0;
    }
    $candidateId = trim($candidateId);
    if ($candidateId === '') {
        return 0.0;
    }
    try {
        $st = $db->prepare(
            'SELECT COALESCE(SUM(amount), 0) FROM payment_links
             WHERE candidate_id = ? AND amount > 0'
        );
        $st->execute([$candidateId]);
        return round((float) ($st->fetchColumn() ?: 0) / 100, 2);
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Final pitch = max(stored pitch, sum of all linked payment link totals). */
function paymentCandidatesEffectivePitch(PDO $db, array $candidate): float
{
    $stored = round((float) ($candidate['pitch_price'] ?? 0), 2);
    $id = trim((string) ($candidate['id'] ?? ''));
    if ($id === '') {
        return $stored;
    }
    return max($stored, paymentCandidatesSumLinkTotalsRupees($db, $id));
}

/** Persist pitch when link totals (summed) exceed stored pitch. Returns effective pitch. */
function paymentCandidatesSyncPitchFromLinks(PDO $db, string $candidateId): float
{
    $candidateId = trim($candidateId);
    if ($candidateId === '') {
        return 0.0;
    }
    $st = $db->prepare('SELECT * FROM payment_candidates WHERE id = ? LIMIT 1');
    $st->execute([$candidateId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return 0.0;
    }
    $effective = paymentCandidatesEffectivePitch($db, $row);
    $stored = round((float) ($row['pitch_price'] ?? 0), 2);
    if ($effective > $stored + 0.001) {
        $db->prepare('UPDATE payment_candidates SET pitch_price = ? WHERE id = ?')
            ->execute([$effective, $candidateId]);
    }
    return $effective;
}

/**
 * Backfill candidates from existing payment_links + manual_payments (idempotent).
 * Scoped by org and optional owner user ids.
 *
 * @param string[]|null $ownerUserIds null = all owners in org (or all if org null)
 * @return array{links: int, manuals: int, candidates: int}
 */
function paymentCandidatesBackfillLegacy(PDO $db, ?string $orgId, ?array $ownerUserIds = null): array
{
    paymentCandidatesEnsureSchema($db);
    $stats = ['links' => 0, 'manuals' => 0, 'candidates' => 0];
    $orgId = $orgId !== null ? trim($orgId) : '';

    $ownerFilter = null;
    if (is_array($ownerUserIds) && count($ownerUserIds) > 0) {
        $ownerFilter = array_values(array_filter(array_map('strval', $ownerUserIds)));
    }

    // --- Payment links ---
    if (syncpediaColumnExists($db, 'payment_links', 'candidate_id')) {
        $where = ['1=1'];
        $params = [];
        if ($orgId !== '') {
            $where[] = 'org_id = ?';
            $params[] = $orgId;
        }
        if ($ownerFilter !== null) {
            $in = implode(',', array_fill(0, count($ownerFilter), '?'));
            $where[] = "salesperson_id IN ({$in})";
            $params = array_merge($params, $ownerFilter);
        }
        $sql = 'SELECT * FROM payment_links WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at ASC LIMIT 2000';
        try {
            $st = $db->prepare($sql);
            $st->execute($params);
            $links = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            error_log('[payment_candidates] backfill links: ' . $e->getMessage());
            $links = [];
        }

        foreach ($links as $link) {
            $owner = trim((string) ($link['salesperson_id'] ?? ''));
            $linkOrg = trim((string) ($link['org_id'] ?? $orgId));
            $plinkId = trim((string) ($link['razorpay_payment_link_id'] ?? ''));
            if ($owner === '' || $owner === 'unknown' || $linkOrg === '' || $plinkId === '') {
                continue;
            }
            $linkNotes = json_decode((string) ($link['notes'] ?? ''), true);
            $linkSource = is_array($linkNotes)
                ? strtolower(trim((string) ($linkNotes['source'] ?? $linkNotes['crm_source'] ?? '')))
                : '';
            $linkPaid = (int) ($link['amount_paid'] ?? 0);
            $linkStatus = strtolower(trim((string) ($link['status'] ?? '')));
            if ($linkSource === 'lead_form' && $linkPaid <= 0 && !in_array($linkStatus, ['paid', 'partially_paid'], true)) {
                continue;
            }
            $name = trim((string) ($link['customer_name'] ?? '')) ?: 'Customer';
            $email = trim((string) ($link['customer_email'] ?? ''));
            $phone = trim((string) ($link['customer_phone'] ?? ''));
            $amountPaise = (int) ($link['amount'] ?? 0);
            $paidPaise = (int) ($link['amount_paid'] ?? 0);
            $pitch = $amountPaise > 0 ? round($amountPaise / 100, 2) : 0.0;

            $candidateId = trim((string) ($link['candidate_id'] ?? ''));
            if ($candidateId === '') {
                $existing = null;
                if ($email !== '' || $phone !== '') {
                    $existing = paymentCandidatesFindExisting($db, $linkOrg, $owner, $email, $phone);
                }
                if ($existing) {
                    $candidateId = (string) $existing['id'];
                } else {
                    $candidateId = generateUUID();
                    $phoneNorm = paymentCandidatesNormPhone($phone);
                    $emailNorm = paymentCandidatesNormEmail($email);
                    // Unique fallback so links without email/phone still group per-link.
                    if ($phoneNorm === '' && $emailNorm === '') {
                        $emailNorm = 'plink:' . strtolower($plinkId);
                    }
                    try {
                        $db->prepare(
                            'INSERT INTO payment_candidates
                             (id, org_id, owner_user_id, customer_name, customer_email, customer_phone,
                              phone_norm, email_norm, pitch_price, lead_id)
                             VALUES (?,?,?,?,?,?,?,?,?,NULL)'
                        )->execute([
                            $candidateId,
                            $linkOrg,
                            $owner,
                            $name,
                            $email !== '' ? $email : null,
                            $phone !== '' ? $phone : null,
                            $phoneNorm !== '' ? $phoneNorm : null,
                            $emailNorm !== '' ? $emailNorm : null,
                            0,
                        ]);
                        $stats['candidates']++;
                    } catch (Throwable $e) {
                        // Race / duplicate — try find again
                        $existing = paymentCandidatesFindExisting($db, $linkOrg, $owner, $email, $phone);
                        if (!$existing) {
                            continue;
                        }
                        $candidateId = (string) $existing['id'];
                    }
                }
                try {
                    $db->prepare(
                        'UPDATE payment_links SET candidate_id = ? WHERE razorpay_payment_link_id = ? LIMIT 1'
                    )->execute([$candidateId, $plinkId]);
                    $stats['links']++;
                } catch (Throwable $e) {
                    // ignore
                }
            }

            if ($candidateId !== '' && $paidPaise > 0) {
                // Ensure at least one installment row for legacy paid amount.
                $cnt = 0;
                try {
                    $c = $db->prepare(
                        'SELECT COUNT(*) FROM payment_candidate_link_payments
                         WHERE candidate_id = ? AND razorpay_payment_link_id = ?'
                    );
                    $c->execute([$candidateId, $plinkId]);
                    $cnt = (int) $c->fetchColumn();
                } catch (Throwable $e) {
                    $cnt = 0;
                }
                if ($cnt === 0) {
                    $paidAt = null;
                    if (!empty($link['updated_at'])) {
                        $paidAt = (string) $link['updated_at'];
                    } elseif (!empty($link['created_at'])) {
                        $paidAt = (string) $link['created_at'];
                    }
                    paymentCandidatesRecordLinkPayment(
                        $db,
                        $candidateId,
                        $plinkId,
                        $paidPaise,
                        null,
                        $paidAt,
                    );
                }
            }

            if ($candidateId !== '') {
                paymentCandidatesSyncPitchFromLinks($db, $candidateId);
            }
        }
    }

    // --- Manual payments ---
    if (syncpediaColumnExists($db, 'manual_payments', 'candidate_id')) {
        $where = ['(candidate_id IS NULL OR candidate_id = \'\')'];
        $params = [];
        if ($orgId !== '') {
            $where[] = 'org_id = ?';
            $params[] = $orgId;
        }
        if ($ownerFilter !== null) {
            $in = implode(',', array_fill(0, count($ownerFilter), '?'));
            $where[] = "submitted_by IN ({$in})";
            $params = array_merge($params, $ownerFilter);
        }
        $sql = 'SELECT * FROM manual_payments WHERE ' . implode(' AND ', $where)
            . ' ORDER BY COALESCE(paid_at, created_at) ASC LIMIT 2000';
        try {
            $st = $db->prepare($sql);
            $st->execute($params);
            $manuals = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            error_log('[payment_candidates] backfill manuals: ' . $e->getMessage());
            $manuals = [];
        }

        $instSeq = []; // candidate_id => next installment number
        foreach ($manuals as $mp) {
            $owner = trim((string) ($mp['submitted_by'] ?? ''));
            $mpOrg = trim((string) ($mp['org_id'] ?? $orgId));
            $mpId = trim((string) ($mp['id'] ?? ''));
            if ($owner === '' || $mpOrg === '' || $mpId === '') {
                continue;
            }
            $name = trim((string) ($mp['customer_name'] ?? '')) ?: 'Customer';
            $email = trim((string) ($mp['customer_email'] ?? ''));
            $phone = trim((string) ($mp['customer_phone'] ?? ''));
            $amount = round((float) ($mp['amount'] ?? 0), 2);
            if ($email === '' && $phone === '') {
                continue;
            }

            $existing = paymentCandidatesFindExisting($db, $mpOrg, $owner, $email, $phone);
            if ($existing) {
                $candidateId = (string) $existing['id'];
            } else {
                $candidateId = generateUUID();
                $phoneNorm = paymentCandidatesNormPhone($phone);
                $emailNorm = paymentCandidatesNormEmail($email);
                try {
                    $db->prepare(
                        'INSERT INTO payment_candidates
                         (id, org_id, owner_user_id, customer_name, customer_email, customer_phone,
                          phone_norm, email_norm, pitch_price, lead_id)
                         VALUES (?,?,?,?,?,?,?,?,?,NULL)'
                    )->execute([
                        $candidateId,
                        $mpOrg,
                        $owner,
                        $name,
                        $email !== '' ? $email : null,
                        $phone !== '' ? $phone : null,
                        $phoneNorm !== '' ? $phoneNorm : null,
                        $emailNorm !== '' ? $emailNorm : null,
                        0,
                    ]);
                    $stats['candidates']++;
                } catch (Throwable $e) {
                    $existing = paymentCandidatesFindExisting($db, $mpOrg, $owner, $email, $phone);
                    if (!$existing) {
                        continue;
                    }
                    $candidateId = (string) $existing['id'];
                }
            }

            if (!isset($instSeq[$candidateId])) {
                $instSeq[$candidateId] = paymentCandidatesNextInstallmentNumber($db, $candidateId);
            }
            $instNo = $instSeq[$candidateId];
            $instSeq[$candidateId] = $instNo + 1;

            try {
                $db->prepare(
                    'UPDATE manual_payments SET candidate_id = ?, installment_number = COALESCE(installment_number, ?) WHERE id = ?'
                )->execute([$candidateId, $instNo, $mpId]);
                $stats['manuals']++;
            } catch (Throwable $e) {
                // ignore
            }

            paymentCandidatesSyncPitchFromLinks($db, $candidateId);
        }
    }

    // Re-sync pitch for all candidates in scope (sum of link totals vs stored pitch).
    $syncWhere = ['1=1'];
    $syncParams = [];
    if ($orgId !== '') {
        $syncWhere[] = 'org_id = ?';
        $syncParams[] = $orgId;
    }
    if ($ownerFilter !== null) {
        $in = implode(',', array_fill(0, count($ownerFilter), '?'));
        $syncWhere[] = "owner_user_id IN ({$in})";
        $syncParams = array_merge($syncParams, $ownerFilter);
    }
    try {
        $syncSt = $db->prepare(
            'SELECT id FROM payment_candidates WHERE ' . implode(' AND ', $syncWhere) . ' LIMIT 2000'
        );
        $syncSt->execute($syncParams);
        foreach ($syncSt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
            paymentCandidatesSyncPitchFromLinks($db, (string) $cid);
        }
    } catch (Throwable $e) {
        error_log('[payment_candidates] backfill pitch sync: ' . $e->getMessage());
    }

    return $stats;
}

function paymentCandidatesLinkPaymentLink(
    PDO $db,
    string $orgId,
    string $ownerUserId,
    string $razorpayLinkId,
    string $customerName,
    string $customerEmail,
    string $customerPhone,
    ?string $leadId = null,
): void {
    if (!syncpediaColumnExists($db, 'payment_links', 'candidate_id')) {
        return;
    }
    paymentCandidatesEnsureSchema($db);
    $orgId = trim($orgId);
    $ownerUserId = trim($ownerUserId);
    if ($orgId === '' || $ownerUserId === '' || trim($razorpayLinkId) === '') {
        return;
    }

    $existing = paymentCandidatesFindExisting($db, $orgId, $ownerUserId, $customerEmail, $customerPhone);
    if (!$existing) {
        $id = generateUUID();
        $phoneNorm = paymentCandidatesNormPhone($customerPhone);
        $emailNorm = paymentCandidatesNormEmail($customerEmail);
        $db->prepare(
            'INSERT INTO payment_candidates
             (id, org_id, owner_user_id, customer_name, customer_email, customer_phone,
              phone_norm, email_norm, pitch_price, lead_id)
             VALUES (?,?,?,?,?,?,?,?,0,?)'
        )->execute([
            $id,
            $orgId,
            $ownerUserId,
            trim($customerName) ?: 'Customer',
            trim($customerEmail) ?: null,
            trim($customerPhone) ?: null,
            $phoneNorm !== '' ? $phoneNorm : null,
            $emailNorm !== '' ? $emailNorm : null,
            $leadId ?: null,
        ]);
        $candidateId = $id;
    } else {
        $candidateId = (string) $existing['id'];
    }

    $db->prepare(
        'UPDATE payment_links SET candidate_id = ? WHERE razorpay_payment_link_id = ? LIMIT 1'
    )->execute([$candidateId, $razorpayLinkId]);

    paymentCandidatesSyncPitchFromLinks($db, $candidateId);
}

/**
 * Candidate IDs that only have unpaid lead-form payment links (hide until Razorpay marks paid).
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<string, true>
 */
function paymentCandidatesUnpaidLeadFormOnlyIds(PDO $db, array $rows): array
{
    $ids = [];
    foreach ($rows as $row) {
        $id = trim((string) ($row['id'] ?? ''));
        if ($id !== '') {
            $ids[] = $id;
        }
    }
    if ($ids === [] || !syncpediaColumnExists($db, 'payment_links', 'candidate_id')) {
        return [];
    }
    $hide = [];
    foreach (array_chunk($ids, 200) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $db->prepare(
                "SELECT candidate_id, notes, amount_paid, status FROM payment_links WHERE candidate_id IN ($ph)"
            );
            $st->execute($chunk);
            $by = [];
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                if (!is_array($r)) {
                    continue;
                }
                $cid = trim((string) ($r['candidate_id'] ?? ''));
                if ($cid !== '') {
                    $by[$cid][] = $r;
                }
            }
            foreach ($by as $cid => $links) {
                $hasLeadForm = false;
                $onlyUnpaidLeadForm = true;
                foreach ($links as $link) {
                    $notes = json_decode((string) ($link['notes'] ?? ''), true);
                    $src = is_array($notes)
                        ? strtolower(trim((string) ($notes['source'] ?? $notes['crm_source'] ?? '')))
                        : '';
                    $paid = (int) ($link['amount_paid'] ?? 0);
                    $status = strtolower(trim((string) ($link['status'] ?? '')));
                    $isPaid = $paid > 0 || in_array($status, ['paid', 'partially_paid'], true);
                    if ($src === 'lead_form') {
                        $hasLeadForm = true;
                        if ($isPaid) {
                            $onlyUnpaidLeadForm = false;
                            break;
                        }
                    } else {
                        $onlyUnpaidLeadForm = false;
                        break;
                    }
                }
                if ($hasLeadForm && $onlyUnpaidLeadForm) {
                    $hide[$cid] = true;
                }
            }
        } catch (Throwable $e) {
            error_log('[payment_candidates] unpaid lead_form filter: ' . $e->getMessage());
        }
    }
    if ($hide === []) {
        return [];
    }
    $hideIds = array_keys($hide);
    foreach (array_chunk($hideIds, 200) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $db->prepare(
                "SELECT candidate_id FROM manual_payments WHERE candidate_id IN ($ph) AND status = 'approved' LIMIT 500"
            );
            $st->execute($chunk);
            while ($cid = $st->fetchColumn()) {
                unset($hide[(string) $cid]);
            }
        } catch (Throwable $e) {
            /* ignore */
        }
    }
    return $hide;
}

/**
 * @return array{sql: string, params: array, owner_only: bool}
 */
function paymentCandidatesListScope(PDO $db, array $tokenData): array
{
    $role = syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? ''));
    $userId = trim((string) ($tokenData['user_id'] ?? ''));
    if ($role === 'super_admin') {
        $qOrg = trim((string) ($_GET['org_id'] ?? ''));
        if ($qOrg !== '') {
            return ['sql' => 'pc.org_id = ?', 'params' => [$qOrg], 'owner_only' => false];
        }
        return ['sql' => '1=1', 'params' => [], 'owner_only' => false];
    }
    $orgId = resolveCreatorOrgId($db, $tokenData);

    if ($role === 'super_admin' && ($orgId === null || $orgId === '')) {
        return ['sql' => '1=1', 'params' => [], 'owner_only' => false];
    }
    if (in_array($role, ['admin', 'org', 'super_admin', 'operational_manager'], true) && $orgId) {
        return ['sql' => 'pc.org_id = ?', 'params' => [$orgId], 'owner_only' => false];
    }
    if ($role === 'manager') {
        $visible = hierarchyGetVisibleUserIds($db, $tokenData);
        if (empty($visible)) {
            $visible = $userId !== '' ? [$userId] : ['__none__'];
        }
        $in = implode(',', array_fill(0, count($visible), '?'));
        $params = array_values($visible);
        $sql = "pc.owner_user_id IN ({$in})";
        if ($orgId) {
            $sql .= ' AND pc.org_id = ?';
            $params[] = $orgId;
        }
        return ['sql' => $sql, 'params' => $params, 'owner_only' => false];
    }
    return [
        'sql' => 'pc.org_id = ? AND pc.owner_user_id = ?',
        'params' => [$orgId ?: '__none__', $userId !== '' ? $userId : '__none__'],
        'owner_only' => true,
    ];
}

function paymentCandidatesTotalsForRow(PDO $db, array $candidate, ?int $fromUnix = null, ?int $toUnix = null): array
{
    $lifetime = paymentCandidatesComputeTotals($db, $candidate);
    if ($fromUnix === null && $toUnix === null) {
        return $lifetime;
    }
    $periodPaid = paymentCandidatesSumPaidInPeriod($db, (string) ($candidate['id'] ?? ''), $fromUnix, $toUnix);
    return array_merge($lifetime, $periodPaid, [
 'first_installment_date' => paymentCandidatesFirstInstallmentDate($db, (string) ($candidate['id'] ?? '')),
 ]);
}
/**
 * Date (YYYY-MM-DD) of the candidate's first paid installment.
 * Used for timeline scoping so a candidate belongs to the period of their 1st payment,
 * not every period in which they happen to have any installment.
 */
function paymentCandidatesFirstInstallmentDate(PDO $db, string $candidateId): ?string
{
 $candidateId = trim($candidateId);
 if ($candidateId === '') return null;
 try {
 $st = $db->prepare(
 "SELECT DATE_FORMAT(COALESCE(mp.paid_at, mp.created_at), '%Y-%m-%d') AS d
 FROM manual_payments mp
 WHERE mp.candidate_id = ? AND mp.status = 'approved'
 ORDER BY COALESCE(mp.paid_at, mp.created_at) ASC, mp.installment_number ASC
 LIMIT 1"
 );
 $st->execute([$candidateId]);
 $manual = $st->fetchColumn();
 } catch (Throwable $e) {
 $manual = false;
 }
 if ($manual) return (string) $manual;

 try {
 $ls = $db->prepare(
 "SELECT DATE_FORMAT(COALESCE(lp.paid_at, lp.created_at), '%Y-%m-%d') AS d
 FROM payment_candidate_link_payments lp
 WHERE lp.candidate_id = ?
 ORDER BY COALESCE(lp.paid_at, lp.created_at) ASC
 LIMIT 1"
 );
 $ls->execute([$candidateId]);
 $link = $ls->fetchColumn();
 } catch (Throwable $e) {
 $link = false;
 }
 if ($link) return (string) $link;

 if (syncpediaColumnExists($db, 'payment_links', 'candidate_id')) {
 try {
 $fb = $db->prepare(
 "SELECT DATE_FORMAT(COALESCE(pl.updated_at, pl.created_at), '%Y-%m-%d') AS d
 FROM payment_links pl
 WHERE pl.candidate_id = ? AND pl.amount_paid > 0
 ORDER BY COALESCE(pl.updated_at, pl.created_at) ASC
 LIMIT 1"
 );
 $fb->execute([$candidateId]);
 $fallback = $fb->fetchColumn();
 } catch (Throwable $e) {
 $fallback = false;
 }
 if ($fallback) return (string) $fallback;
 }
 return null;
}


/**
 * Sum approved manual + link payments in a period (paid_at, else upload/created_at).
 *
 * @return array{total_paid: float, installment_count: int, manual_count: int, link_count: int}
 */
function paymentCandidatesSumPaidInPeriod(
    PDO $db,
    string $candidateId,
    ?int $fromUnix,
    ?int $toUnix
): array {
    $candidateId = trim($candidateId);
    if ($candidateId === '') {
        return ['total_paid' => 0.0, 'installment_count' => 0, 'manual_count' => 0, 'link_count' => 0];
    }
    $from = $fromUnix ?? 0;
    $to = $toUnix ?? PHP_INT_MAX;

    $manualPaid = 0.0;
    $manualCount = 0;
    try {
        $st = $db->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) AS s,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS c_ok
             FROM manual_payments
             WHERE candidate_id = ?
               AND UNIX_TIMESTAMP(COALESCE(paid_at, created_at)) >= ?
               AND UNIX_TIMESTAMP(COALESCE(paid_at, created_at)) <= ?"
        );
        $st->execute([$candidateId, $from, $to]);
        $mr = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $manualPaid = round((float) ($mr['s'] ?? 0), 2);
        $manualCount = (int) ($mr['c_ok'] ?? 0);
    } catch (Throwable $e) {
        // ignore
    }

    $linkSum = paymentCandidatesSumLinkPaidRupees($db, $candidateId, $fromUnix, $toUnix);
    $linkPaid = (float) ($linkSum['paid'] ?? 0);
    $linkCount = (int) ($linkSum['count'] ?? 0);

    $totalPaid = round($manualPaid + $linkPaid, 2);
    return [
        'total_paid' => $totalPaid,
        'installment_count' => $manualCount + $linkCount,
        'manual_count' => $manualCount,
        'link_count' => $linkCount,
    ];
}

/**
 * Lifetime totals for a candidate (pitch, paid, status). Payment dates: paid_at then created_at.
 *
 * @return array<string, mixed>
 */
function paymentCandidatesComputeTotals(PDO $db, array $candidate): array
{
    $id = (string) ($candidate['id'] ?? '');
    $pitch = paymentCandidatesEffectivePitch($db, $candidate);

    $manualPaid = 0.0;
    $manualCount = 0;
    $manualPending = 0;
    try {
        $st = $db->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) AS s,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS c_ok,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS c_pending
             FROM manual_payments WHERE candidate_id = ?"
        );
        $st->execute([$id]);
        $mr = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $manualPaid = round((float) ($mr['s'] ?? 0), 2);
        $manualCount = (int) ($mr['c_ok'] ?? 0);
        $manualPending = (int) ($mr['c_pending'] ?? 0);
    } catch (Throwable $e) {
        // candidate_id column may be missing on older DBs before ensureSchema runs.
    }

    $linkSum = paymentCandidatesSumLinkPaidRupees($db, $id);
    $linkPaid = (float) ($linkSum['paid'] ?? 0);
    $linkCount = (int) ($linkSum['count'] ?? 0);

    $totalPaid = round($manualPaid + $linkPaid, 2);
    // Negative when overpaid — clamping to 0 here silently broke the
    // pitch - collected = remaining identity on the aggregate cards and hid
    // overpayments that should be flagged, not zeroed out.
    $remaining = $pitch > 0 ? round($pitch - $totalPaid, 2) : 0;
    $installments = $manualCount + $manualPending + $linkCount;
    $enrolled = paymentCandidatesIsEnrolled($db, $candidate);

    if ($pitch <= 0) {
        $status = 'no_pitch';
    } elseif ($totalPaid + 0.001 >= $pitch) {
        $status = 'cleared';
    } else {
        $status = 'in_progress';
    }

    return [
        'pitch_price' => $pitch,
        'total_paid' => $totalPaid,
        'remaining' => $remaining,
        'installment_count' => $installments,
        'manual_count' => $manualCount,
        'manual_pending_count' => $manualPending,
        'link_count' => $linkCount,
        'status' => $status,
        'enrolled' => $enrolled,
    ];
}

/**
 * Org-wide "collected" total, computed candidate-by-candidate with the exact same
 * manual + Razorpay-link logic as the Payment Records page (paymentCandidatesComputeTotals)
 * — so the Organizations / Dashboard revenue card can never drift from what Payment Records
 * shows. A raw SUM(payment_links.amount_paid) undercounts: Payment Records' own figure comes
 * from the per-installment ledger (payment_candidate_link_payments), capped by amount_paid,
 * not amount_paid directly.
 */
function paymentCandidatesOrgRevenue(PDO $db, string $orgId): float {
    $orgId = trim($orgId);
    if ($orgId === '') {
        return 0.0;
    }
    try {
        $st = $db->prepare('SELECT * FROM payment_candidates WHERE org_id = ?');
        $st->execute([$orgId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return 0.0;
    }
    $total = 0.0;
    foreach ($rows as $candidate) {
        try {
            $totals = paymentCandidatesComputeTotals($db, $candidate);
            $total += (float) ($totals['total_paid'] ?? 0);
        } catch (Throwable $e) {
            // skip a single bad row rather than failing the whole org total
        }
    }
    return round($total, 2);
}

/** True when candidate is linked to an enrolled student or enrolled lead. */
function paymentCandidatesIsEnrolled(PDO $db, array $candidate): bool
{
    $orgId = trim((string) ($candidate['org_id'] ?? ''));
    $leadId = trim((string) ($candidate['lead_id'] ?? ''));
    if ($leadId !== '') {
        try {
            $st = $db->prepare('SELECT id FROM students WHERE lead_id = ? LIMIT 1');
            $st->execute([$leadId]);
            if ($st->fetchColumn()) {
                return true;
            }
            $ls = $db->prepare(
                "SELECT id FROM leads WHERE id = ? AND LOWER(TRIM(COALESCE(status, ''))) IN ('enrolled', 'converted') LIMIT 1"
            );
            $ls->execute([$leadId]);
            if ($ls->fetchColumn()) {
                return true;
            }
        } catch (Throwable $e) {
            // ignore
        }
    }

    $email = paymentCandidatesNormEmail(
        (string) ($candidate['customer_email'] ?? ($candidate['email_norm'] ?? ''))
    );
    $phone = paymentCandidatesNormPhone(
        (string) ($candidate['customer_phone'] ?? ($candidate['phone_norm'] ?? ''))
    );

    if ($orgId === '' || ($email === '' && $phone === '')) {
        return false;
    }

    $index = paymentCandidatesOrgStudentContactIndex($db, $orgId);
    if ($email !== '' && isset($index['emails'][$email])) {
        return true;
    }
    if ($phone !== '' && isset($index['phones'][$phone])) {
        return true;
    }

    return false;
}

/**
 * One students contact scan per org per request (avoids N×500 row loads on list).
 *
 * @return array{emails: array<string,true>, phones: array<string,true>}
 */
function paymentCandidatesOrgStudentContactIndex(PDO $db, string $orgId): array
{
    static $cache = [];
    $orgId = trim($orgId);
    if ($orgId === '') {
        return ['emails' => [], 'phones' => []];
    }
    if (isset($cache[$orgId])) {
        return $cache[$orgId];
    }
    $emails = [];
    $phones = [];
    try {
        $st = $db->prepare(
            "SELECT email, phone FROM students
             WHERE org_id = ?
               AND (
                 (email IS NOT NULL AND TRIM(email) <> '')
                 OR (phone IS NOT NULL AND TRIM(phone) <> '')
               )
             LIMIT 5000"
        );
        $st->execute([$orgId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $sr) {
            $em = paymentCandidatesNormEmail((string) ($sr['email'] ?? ''));
            if ($em !== '') {
                $emails[$em] = true;
            }
            $ph = paymentCandidatesNormPhone((string) ($sr['phone'] ?? ''));
            if ($ph !== '') {
                $phones[$ph] = true;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    $cache[$orgId] = ['emails' => $emails, 'phones' => $phones];
    return $cache[$orgId];
}

/**
 * Match a payment candidate for an enrolled student (org-wide, any rep).
 *
 * @param array<string, mixed> $student
 */
function paymentCandidatesFindForStudent(PDO $db, string $orgId, array $student): ?array
{
    paymentCandidatesEnsureSchema($db);
    $orgId = trim($orgId);
    if ($orgId === '') {
        return null;
    }

    $leadId = trim((string) ($student['lead_id'] ?? $student['source_lead_id'] ?? ''));
    if ($leadId !== '') {
        $st = $db->prepare(
            'SELECT * FROM payment_candidates WHERE org_id = ? AND lead_id = ? ORDER BY updated_at DESC LIMIT 1'
        );
        $st->execute([$orgId, $leadId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }

    $emailNorm = paymentCandidatesNormEmail(
        (string) ($student['email'] ?? $student['lead_email'] ?? '')
    );
    if ($emailNorm !== '') {
        $st = $db->prepare(
            'SELECT * FROM payment_candidates WHERE org_id = ? AND email_norm = ? ORDER BY updated_at DESC LIMIT 1'
        );
        $st->execute([$orgId, $emailNorm]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }

    $phoneNorm = paymentCandidatesNormPhone(
        (string) ($student['phone'] ?? $student['lead_phone'] ?? '')
    );
    if ($phoneNorm !== '') {
        $st = $db->prepare(
            'SELECT * FROM payment_candidates WHERE org_id = ? AND phone_norm = ? ORDER BY updated_at DESC LIMIT 1'
        );
        $st->execute([$orgId, $phoneNorm]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }

    $name = strtolower(trim((string) ($student['name'] ?? $student['lead_contact_name'] ?? '')));
    if ($name !== '') {
        $st = $db->prepare(
            'SELECT * FROM payment_candidates
             WHERE org_id = ? AND LOWER(TRIM(customer_name)) = ?
             ORDER BY updated_at DESC LIMIT 1'
        );
        $st->execute([$orgId, $name]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }

    return null;
}

/**
 * Attach payment candidate paid/pitch summary to student list rows.
 * Batched: avoids N×(find + totals) queries that hung Students on large orgs.
 *
 * @param list<array<string, mixed>> $rows
 */
function studentsAttachPaymentSummaries(PDO $db, array &$rows): void
{
    if ($rows === []) {
        return;
    }
    paymentCandidatesEnsureSchema($db);

    $byOrg = [];
    foreach ($rows as $idx => $row) {
        if (!is_array($row)) {
            continue;
        }
        $orgId = trim((string) ($row['org_id'] ?? ''));
        if ($orgId === '') {
            $rows[$idx]['payment_summary'] = null;
            continue;
        }
        $byOrg[$orgId][] = $idx;
    }

    foreach ($byOrg as $orgId => $indexes) {
        $leadIds = [];
        $emails = [];
        $phones = [];
        $names = [];
        foreach ($indexes as $idx) {
            $row = $rows[$idx];
            $leadId = trim((string) ($row['lead_id'] ?? $row['source_lead_id'] ?? ''));
            if ($leadId !== '') {
                $leadIds[$leadId] = true;
            }
            $em = paymentCandidatesNormEmail((string) ($row['email'] ?? $row['lead_email'] ?? ''));
            if ($em !== '') {
                $emails[$em] = true;
            }
            $ph = paymentCandidatesNormPhone((string) ($row['phone'] ?? $row['lead_phone'] ?? ''));
            if ($ph !== '') {
                $phones[$ph] = true;
            }
            $nm = strtolower(trim((string) ($row['name'] ?? $row['lead_contact_name'] ?? '')));
            if ($nm !== '') {
                $names[$nm] = true;
            }
        }

        $candidates = [];
        $parts = ['org_id = ?'];
        $params = [$orgId];
        $or = [];
        $leadList = array_keys($leadIds);
        if ($leadList !== []) {
            $ph = implode(',', array_fill(0, count($leadList), '?'));
            $or[] = "lead_id IN ($ph)";
            $params = array_merge($params, $leadList);
        }
        $emailList = array_keys($emails);
        if ($emailList !== []) {
            $ph = implode(',', array_fill(0, count($emailList), '?'));
            $or[] = "email_norm IN ($ph)";
            $params = array_merge($params, $emailList);
        }
        $phoneList = array_keys($phones);
        if ($phoneList !== []) {
            $ph = implode(',', array_fill(0, count($phoneList), '?'));
            $or[] = "phone_norm IN ($ph)";
            $params = array_merge($params, $phoneList);
        }
        $nameList = array_keys($names);
        if ($nameList !== []) {
            $ph = implode(',', array_fill(0, count($nameList), '?'));
            $or[] = "LOWER(TRIM(customer_name)) IN ($ph)";
            $params = array_merge($params, $nameList);
        }
        if ($or === []) {
            foreach ($indexes as $idx) {
                $rows[$idx]['payment_summary'] = null;
            }
            continue;
        }
        $sql = 'SELECT id, org_id, lead_id, email_norm, phone_norm, customer_name, pitch_price, updated_at
                FROM payment_candidates
                WHERE ' . $parts[0] . ' AND (' . implode(' OR ', $or) . ')
                ORDER BY updated_at DESC
                LIMIT 2000';
        try {
            $st = $db->prepare($sql);
            $st->execute($params);
            $candidates = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            error_log('[studentsAttachPaymentSummaries] ' . $e->getMessage());
            foreach ($indexes as $idx) {
                $rows[$idx]['payment_summary'] = null;
            }
            continue;
        }

        $byLead = [];
        $byEmail = [];
        $byPhone = [];
        $byName = [];
        foreach ($candidates as $c) {
            $cid = (string) ($c['id'] ?? '');
            if ($cid === '') {
                continue;
            }
            $lid = trim((string) ($c['lead_id'] ?? ''));
            if ($lid !== '' && !isset($byLead[$lid])) {
                $byLead[$lid] = $c;
            }
            $em = trim((string) ($c['email_norm'] ?? ''));
            if ($em !== '' && !isset($byEmail[$em])) {
                $byEmail[$em] = $c;
            }
            $phn = trim((string) ($c['phone_norm'] ?? ''));
            if ($phn !== '' && !isset($byPhone[$phn])) {
                $byPhone[$phn] = $c;
            }
            $nm = strtolower(trim((string) ($c['customer_name'] ?? '')));
            if ($nm !== '' && !isset($byName[$nm])) {
                $byName[$nm] = $c;
            }
        }

        $matched = [];
        foreach ($indexes as $idx) {
            $row = $rows[$idx];
            $cand = null;
            $leadId = trim((string) ($row['lead_id'] ?? $row['source_lead_id'] ?? ''));
            if ($leadId !== '' && isset($byLead[$leadId])) {
                $cand = $byLead[$leadId];
            }
            if (!$cand) {
                $em = paymentCandidatesNormEmail((string) ($row['email'] ?? $row['lead_email'] ?? ''));
                if ($em !== '' && isset($byEmail[$em])) {
                    $cand = $byEmail[$em];
                }
            }
            if (!$cand) {
                $phn = paymentCandidatesNormPhone((string) ($row['phone'] ?? $row['lead_phone'] ?? ''));
                if ($phn !== '' && isset($byPhone[$phn])) {
                    $cand = $byPhone[$phn];
                }
            }
            if (!$cand) {
                $nm = strtolower(trim((string) ($row['name'] ?? $row['lead_contact_name'] ?? '')));
                if ($nm !== '' && isset($byName[$nm])) {
                    $cand = $byName[$nm];
                }
            }
            if (!$cand) {
                $rows[$idx]['payment_summary'] = null;
                continue;
            }
            $matched[$idx] = $cand;
        }

        $candIds = [];
        foreach ($matched as $cand) {
            $cid = (string) ($cand['id'] ?? '');
            if ($cid !== '') {
                $candIds[$cid] = true;
            }
        }
        $idList = array_keys($candIds);
        $paidById = [];
        if ($idList !== []) {
            $ph = implode(',', array_fill(0, count($idList), '?'));
            try {
                $st = $db->prepare(
                    "SELECT candidate_id,
                            COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) AS paid
                     FROM manual_payments WHERE candidate_id IN ($ph) GROUP BY candidate_id"
                );
                $st->execute($idList);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $mr) {
                    $paidById[(string) ($mr['candidate_id'] ?? '')] =
                        ($paidById[(string) ($mr['candidate_id'] ?? '')] ?? 0) + (float) ($mr['paid'] ?? 0);
                }
            } catch (Throwable $e) {
                // ignore
            }
            try {
                $st = $db->prepare(
                    "SELECT candidate_id, COALESCE(SUM(amount_paise), 0) AS paid_paise
                     FROM payment_candidate_link_payments
                     WHERE candidate_id IN ($ph)
                       AND (
                         razorpay_payment_id NOT LIKE 'delta:%'
                         OR NOT EXISTS (
                           SELECT 1 FROM payment_candidate_link_payments x
                           WHERE x.candidate_id = payment_candidate_link_payments.candidate_id
                             AND x.razorpay_payment_link_id = payment_candidate_link_payments.razorpay_payment_link_id
                             AND x.razorpay_payment_id NOT LIKE 'delta:%'
                         )
                       )
                     GROUP BY candidate_id"
                );
                $st->execute($idList);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $lr) {
                    $cid = (string) ($lr['candidate_id'] ?? '');
                    $paidById[$cid] = ($paidById[$cid] ?? 0) + round(((float) ($lr['paid_paise'] ?? 0)) / 100, 2);
                }
            } catch (Throwable $e) {
                // ignore
            }
        }

        foreach ($matched as $idx => $cand) {
            $cid = (string) ($cand['id'] ?? '');
            // Use stored pitch on list (skip per-row link-sum queries).
            $pitch = round((float) ($cand['pitch_price'] ?? 0), 2);
            $paid = round((float) ($paidById[$cid] ?? 0), 2);
            // Negative when overpaid — see note in paymentCandidatesSummaryFor() above.
            $remaining = $pitch > 0 ? round($pitch - $paid, 2) : 0.0;
            $rows[$idx]['payment_summary'] = [
                'candidate_id' => $cid,
                'pitch_price' => $pitch,
                'total_paid' => $paid,
                'remaining' => $remaining,
            ];
        }
    }
}

function paymentCandidatesFetchInstallments(PDO $db, string $candidateId): array
{
    $items = [];

    // Invoice columns (lib/ManualPaymentInvoice.php) may not exist yet on an older database.
    $invoiceCols = syncpediaColumnExists($db, 'manual_payments', 'invoice_sent_at')
        ? 'mp.invoice_number, mp.invoice_sent_at, mp.invoice_sent_to, mp.invoice_error,'
        : '';
    $st = $db->prepare(
        "SELECT mp.id, mp.amount, mp.paid_at, mp.payment_method, mp.status, mp.installment_number,
                mp.proof_path, mp.created_at, {$invoiceCols} 'manual' AS source
         FROM manual_payments mp
         WHERE mp.candidate_id = ?
         ORDER BY COALESCE(mp.paid_at, mp.created_at) ASC, mp.installment_number ASC"
    );
    $st->execute([$candidateId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $items[] = $row;
    }

    try {
        $ls = $db->prepare(
            "SELECT lp.id, lp.amount_paise, lp.paid_at, lp.created_at, lp.razorpay_payment_id,
                    lp.razorpay_payment_link_id, 'payment_link' AS source, 'paid' AS status,
                    'razorpay' AS payment_method
             FROM payment_candidate_link_payments lp
             WHERE lp.candidate_id = ?
               AND (
                 lp.razorpay_payment_id NOT LIKE 'delta:%'
                 OR NOT EXISTS (
                   SELECT 1 FROM payment_candidate_link_payments x
                   WHERE x.candidate_id = lp.candidate_id
                     AND x.razorpay_payment_link_id = lp.razorpay_payment_link_id
                     AND x.razorpay_payment_id NOT LIKE 'delta:%'
                 )
               )
             ORDER BY COALESCE(lp.paid_at, lp.created_at) ASC"
        );
        $ls->execute([$candidateId]);
        foreach ($ls->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $row['amount'] = round((float) ($row['amount_paise'] ?? 0) / 100, 2);
            $items[] = $row;
        }
    } catch (Throwable $e) {
        if (syncpediaColumnExists($db, 'payment_links', 'candidate_id')) {
            $fb = $db->prepare(
                "SELECT razorpay_payment_link_id AS id, amount_paid, created_at, updated_at,
                        description, 'payment_link' AS source, status, 'razorpay' AS payment_method
                 FROM payment_links WHERE candidate_id = ? AND amount_paid > 0"
            );
            $fb->execute([$candidateId]);
            foreach ($fb->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $row['amount'] = round((float) ($row['amount_paid'] ?? 0) / 100, 2);
                $row['paid_at'] = $row['updated_at'] ?? $row['created_at'] ?? null;
                $items[] = $row;
            }
        }
    }

    usort($items, static function ($a, $b) {
        $da = (string) ($a['paid_at'] ?? $a['created_at'] ?? '');
        $dbt = (string) ($b['paid_at'] ?? $b['created_at'] ?? '');
        return strcmp($da, $dbt);
    });

    // Number installments in chronological order for display.
    $n = 0;
    foreach ($items as &$it) {
        $n++;
        if (empty($it['installment_number'])) {
            $it['installment_number'] = $n;
        }
    }
    unset($it);

    return $items;
}

/** Org admin / super_admin, or the rep who owns the candidate (owner_user_id). */
function paymentCandidatesCanEditPitch(array $tokenData, array $candidateRow): bool
{
    $role = syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? ''));
    if (in_array($role, ['super_admin', 'admin', 'org'], true)) {
        return true;
    }
    $userId = trim((string) ($tokenData['user_id'] ?? ''));
    $ownerId = trim((string) ($candidateRow['owner_user_id'] ?? ''));
    return $userId !== '' && $ownerId !== '' && $userId === $ownerId;
}

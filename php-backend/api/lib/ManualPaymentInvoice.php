<?php
// Library file: only included by other endpoints; a direct web request gets a 404.
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}
/**
 * Invoice PDF + email for approved manual payments (Payment Records).
 *
 * Sent once per approved payment, to the student's email: the amount of this payment, the
 * course fee (pitch price), everything paid so far, the remaining balance, and the full
 * payment history. Each payment gets its own invoice; a student who pays in installments
 * receives one email per installment.
 */
require_once __DIR__ . '/../payment_link_receipt.php';
require_once __DIR__ . '/PaymentCandidates.php';

function manualPaymentInvoiceEnsureSchema(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $cols = [
        'invoice_number' => 'VARCHAR(64) DEFAULT NULL',
        'invoice_pdf_path' => 'VARCHAR(500) DEFAULT NULL',
        'invoice_sent_at' => 'DATETIME DEFAULT NULL',
        'invoice_sent_to' => 'VARCHAR(255) DEFAULT NULL',
        'invoice_claimed_at' => 'DATETIME DEFAULT NULL',
        'invoice_error' => 'VARCHAR(500) DEFAULT NULL',
    ];
    foreach ($cols as $col => $def) {
        try {
            if (!syncpediaColumnExists($db, 'manual_payments', $col)) {
                $db->exec("ALTER TABLE `manual_payments` ADD COLUMN `{$col}` {$def}");
            }
        } catch (Throwable $e) {
            error_log("[manual_invoice] alter manual_payments.{$col}: " . $e->getMessage());
        }
    }
}

/** Stable invoice number for a manual payment: MP-YYYYMMDD-XXXXXXXX (same on every resend). */
function manualPaymentInvoiceNumber(array $row): string
{
    $existing = trim((string) ($row['invoice_number'] ?? ''));
    if ($existing !== '') {
        return $existing;
    }
    $dateSrc = trim((string) ($row['paid_at'] ?? '')) ?: trim((string) ($row['created_at'] ?? ''));
    $ts = $dateSrc !== '' ? strtotime($dateSrc) : false;
    $ymd = date('Ymd', $ts !== false ? $ts : time());
    $hex = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($row['id'] ?? '')) ?? '', 0, 8));
    return 'MP-' . $ymd . '-' . ($hex !== '' ? $hex : strtoupper(bin2hex(random_bytes(4))));
}

function manualPaymentInvoiceInr(float $n): string
{
    return 'INR ' . number_format($n, 2, '.', ',');
}

function manualPaymentInvoiceDate(?string $s): string
{
    $s = trim((string) $s);
    if ($s === '') {
        return '';
    }
    $ts = strtotime($s);
    return $ts !== false ? date('d M Y', $ts) : $s;
}

function manualPaymentInvoiceModeLabel(string $mode): string
{
    $mode = trim(str_replace('_', ' ', $mode));
    return $mode === '' ? '—' : ucwords(strtolower($mode));
}

/**
 * Everything the invoice and email show for one approved manual payment.
 *
 * @return array<string, mixed>
 */
function manualPaymentInvoiceContext(PDO $db, array $row): array
{
    $amount = round((float) ($row['amount'] ?? 0), 2);
    $candidate = null;
    $candidateId = trim((string) ($row['candidate_id'] ?? ''));
    if ($candidateId !== '') {
        try {
            $st = $db->prepare('SELECT * FROM payment_candidates WHERE id = ? LIMIT 1');
            $st->execute([$candidateId]);
            $candidate = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $candidate = null;
        }
    }

    $pitch = 0.0;
    $totalPaid = $amount;
    $remaining = 0.0;
    $history = [];
    $course = '';
    if (is_array($candidate)) {
        $totals = paymentCandidatesComputeTotals($db, $candidate);
        $pitch = round((float) ($totals['pitch_price'] ?? 0), 2);
        $totalPaid = round((float) ($totals['total_paid'] ?? $amount), 2);
        $remaining = round((float) ($totals['remaining'] ?? 0), 2);
        foreach (paymentCandidatesFetchInstallments($db, (string) $candidate['id']) as $inst) {
            $status = strtolower(trim((string) ($inst['status'] ?? '')));
            $isManual = (string) ($inst['source'] ?? '') === 'manual';
            if ($isManual && $status !== 'approved') {
                continue; // pending / rejected are not payments yet
            }
            $history[] = [
                'is_this' => $isManual && (string) ($inst['id'] ?? '') === (string) ($row['id'] ?? ''),
                'date' => manualPaymentInvoiceDate((string) ($inst['paid_at'] ?? $inst['created_at'] ?? '')),
                'mode' => $isManual
                    ? manualPaymentInvoiceModeLabel((string) ($inst['payment_method'] ?? ''))
                    : 'Online (payment link)',
                'amount' => round((float) ($inst['amount'] ?? 0), 2),
            ];
        }
        $leadId = trim((string) ($candidate['lead_id'] ?? ''));
        if ($leadId !== '') {
            try {
                $st = $db->prepare('SELECT course_interest FROM leads WHERE id = ? LIMIT 1');
                $st->execute([$leadId]);
                $course = trim((string) ($st->fetchColumn() ?: ''));
            } catch (Throwable $e) {
                $course = '';
            }
        }
    }
    if ($history === []) {
        $history[] = [
            'is_this' => true,
            'date' => manualPaymentInvoiceDate((string) ($row['paid_at'] ?? $row['created_at'] ?? '')),
            'mode' => manualPaymentInvoiceModeLabel((string) ($row['payment_method'] ?? '')),
            'amount' => $amount,
        ];
    }
    $n = 0;
    $installmentNo = 0;
    foreach ($history as &$h) {
        $n++;
        $h['no'] = $n;
        if ($h['is_this']) {
            $installmentNo = $n;
        }
    }
    unset($h);

    $orgId = trim((string) ($row['org_id'] ?? ''));
    $branding = paymentLinkReceiptOrgBranding($orgId !== '' ? $orgId : null);

    return [
        'invoice_number' => manualPaymentInvoiceNumber($row),
        'org_id' => $orgId,
        'org_name' => (string) ($branding['org_name'] ?? 'Syncpedia'),
        'logo_data_uri' => (string) ($branding['logo_data_uri'] ?? ''),
        'customer_name' => trim((string) ($row['customer_name'] ?? '')) ?: 'Student',
        'customer_email' => trim((string) ($row['customer_email'] ?? '')),
        'customer_phone' => trim((string) ($row['customer_phone'] ?? '')),
        'course' => $course,
        'amount' => $amount,
        'paid_on' => manualPaymentInvoiceDate((string) ($row['paid_at'] ?? $row['created_at'] ?? '')),
        'mode' => manualPaymentInvoiceModeLabel((string) ($row['payment_method'] ?? '')),
        'installment_no' => $installmentNo > 0 ? $installmentNo : 1,
        'pitch' => $pitch,
        'total_paid' => $totalPaid,
        'remaining' => $remaining,
        'history' => $history,
        'collected_by' => trim((string) ($row['submitted_by_name'] ?? '')),
        'issued_on' => date('d M Y'),
    ];
}

/** Invoice body rendered to PDF with Dompdf. */
function manualPaymentInvoiceHtml(array $c): string
{
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $logo = $c['logo_data_uri'] !== ''
        ? '<img src="' . $h($c['logo_data_uri']) . '" alt="" style="max-height:56px;max-width:180px;margin-bottom:6px;display:block;"/>'
        : '';
    $hasPitch = $c['pitch'] > 0;
    $balanceRow = '';
    if ($hasPitch) {
        $balanceRow = $c['remaining'] > 0.009
            ? '<tr><td>Remaining balance</td><td align="right" style="color:#b45309;"><strong>' . $h(number_format($c['remaining'], 2)) . '</strong></td></tr>'
            : '<tr><td>Remaining balance</td><td align="right" style="color:#15803d;"><strong>0.00 (fully paid)</strong></td></tr>';
    }
    $historyRows = '';
    foreach ($c['history'] as $p) {
        $style = $p['is_this'] ? ' style="background:#f0fdf4;font-weight:bold;"' : '';
        $historyRows .= '<tr' . $style . '><td>' . $h((string) $p['no']) . '</td><td>' . $h($p['date']) . '</td><td>'
            . $h($p['mode']) . ($p['is_this'] ? ' (this payment)' : '') . '</td><td align="right">'
            . $h(number_format($p['amount'], 2)) . '</td></tr>';
    }

    return '<div style="padding:24px;">'
        . '<table width="100%" style="border:none;"><tr>'
        . '<td style="border:none;vertical-align:top;">' . $logo
        . '<strong style="font-size:18px;color:#0f2318;">' . $h($c['org_name']) . '</strong><br/>'
        . '<span style="font-size:11px;color:#64748b;">Payment Receipt / Invoice</span></td>'
        . '<td style="border:none;vertical-align:top;" align="right"><span style="font-size:14px;font-weight:bold;">INVOICE</span><br/>'
        . '<span style="font-family:monospace;">' . $h($c['invoice_number']) . '</span><br/>'
        . '<span style="font-size:11px;color:#64748b;">Issued ' . $h($c['issued_on']) . '</span></td>'
        . '</tr></table>'
        . '<hr style="border:none;border-top:1px solid #e2e8f0;margin:16px 0;"/>'
        . '<table width="100%" style="border:none;"><tr>'
        . '<td style="border:none;vertical-align:top;width:55%;"><strong>Billed to</strong><br/>' . $h($c['customer_name']) . '<br/>'
        . $h($c['customer_email']) . ($c['customer_phone'] !== '' ? '<br/>' . $h($c['customer_phone']) : '') . '</td>'
        . '<td style="border:none;vertical-align:top;"><strong>Payment</strong><br/>'
        . 'Paid on: ' . $h($c['paid_on']) . '<br/>'
        . 'Mode: ' . $h($c['mode']) . '<br/>'
        . 'Installment: ' . $h((string) $c['installment_no']) . '</td>'
        . '</tr></table>'
        . ($c['course'] !== '' ? '<p><strong>Course:</strong> ' . $h($c['course']) . '</p>' : '')
        . '<table style="margin-top:16px;"><tr><th align="left">Summary</th><th align="right">Amount (INR)</th></tr>'
        . '<tr><td>Amount received (this payment)</td><td align="right"><strong>' . $h(number_format($c['amount'], 2)) . '</strong></td></tr>'
        . ($hasPitch ? '<tr><td>Total course fee</td><td align="right">' . $h(number_format($c['pitch'], 2)) . '</td></tr>' : '')
        . '<tr><td>Total paid to date</td><td align="right">' . $h(number_format($c['total_paid'], 2)) . '</td></tr>'
        . $balanceRow
        . '</table>'
        . '<p style="margin-top:20px;"><strong>Payment history</strong></p>'
        . '<table><tr><th align="left">#</th><th align="left">Date</th><th align="left">Mode</th><th align="right">Amount (INR)</th></tr>'
        . $historyRows
        . '</table>'
        . '<p style="margin-top:24px;font-size:11px;color:#64748b;">This receipt is issued by ' . $h($c['org_name'])
        . ' for a payment recorded and approved in Syncpedia CRM'
        . ($c['collected_by'] !== '' ? ' (collected by ' . $h($c['collected_by']) . ')' : '') . '.</p>'
        . '</div>';
}

/** Plain text PDF when Dompdf is not installed. */
function manualPaymentInvoiceSimplePdf(array $c): string
{
    $lines = [
        [$c['org_name'], 16, true],
        ['PAYMENT RECEIPT / INVOICE  ' . $c['invoice_number'], 12, true],
        ['Issued: ' . $c['issued_on'], 10, false],
        ['', 10, false],
        ['Billed to: ' . $c['customer_name'], 11, false],
        [$c['customer_email'] . ($c['customer_phone'] !== '' ? '  ' . $c['customer_phone'] : ''), 10, false],
    ];
    if ($c['course'] !== '') {
        $lines[] = ['Course: ' . $c['course'], 10, false];
    }
    $lines[] = ['', 10, false];
    $lines[] = ['Amount received (this payment): ' . number_format($c['amount'], 2) . '  on ' . $c['paid_on'] . ' (' . $c['mode'] . ')', 11, false];
    if ($c['pitch'] > 0) {
        $lines[] = ['Total course fee: ' . number_format($c['pitch'], 2), 10, false];
    }
    $lines[] = ['Total paid to date: ' . number_format($c['total_paid'], 2), 10, false];
    if ($c['pitch'] > 0) {
        $lines[] = ['Remaining balance: ' . number_format(max(0, $c['remaining']), 2), 11, false];
    }
    $lines[] = ['', 10, false];
    $lines[] = ['Payment history', 11, false];
    foreach ($c['history'] as $p) {
        $lines[] = [$p['no'] . '.  ' . $p['date'] . '   ' . $p['mode'] . '   ' . number_format($p['amount'], 2) . ($p['is_this'] ? '   <- this payment' : ''), 10, false];
    }

    $w = 595;
    $hgt = 842;
    $content = "0.11 0.62 0.46 RG\n2 w\n36 36 " . ($w - 72) . ' ' . ($hgt - 72) . " re S\n0.05 0.08 0.12 rg\n";
    $y = 64;
    foreach ($lines as [$text, $size, $center]) {
        $y += $size + 8;
        $text = trim((string) $text);
        if ($text === '' || $y > $hgt - 60) {
            continue;
        }
        if (strlen($text) > 95) {
            $text = substr($text, 0, 92) . '...';
        }
        $esc = paymentLinkReceiptPdfEscape($text);
        $x = $center ? max(48, ($w - strlen($text) * $size * 0.5) / 2) : 56;
        $content .= "BT /F1 {$size} Tf {$x} " . ($hgt - $y) . " Td ({$esc}) Tj ET\n";
    }
    $len = strlen($content);
    $objects = [
        "1 0 obj<< /Type /Catalog /Pages 2 0 R >>endobj\n",
        "2 0 obj<< /Type /Pages /Kids [3 0 R] /Count 1 >>endobj\n",
        "3 0 obj<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$w} {$hgt}] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>endobj\n",
        "4 0 obj<< /Length {$len} >>stream\n{$content}endstream endobj\n",
        "5 0 obj<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>endobj\n",
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $obj) {
        $offsets[] = strlen($pdf);
        $pdf .= $obj;
    }
    $xrefPos = strlen($pdf);
    $count = count($objects) + 1;
    $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
    for ($i = 1; $i < $count; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";
    return $pdf;
}

/** Build and store the invoice PDF. Returns the stored relative path, or null. */
function manualPaymentInvoiceWritePdf(array $c): ?string
{
    $filename = 'invoice_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $c['invoice_number']) . '.pdf';
    $dir = syncpediaDocumentStorageDir('payment_invoices');
    $abs = $dir . DIRECTORY_SEPARATOR . syncpediaDocumentSafeFilename($filename);
    if (paymentLinkReceiptRenderHtmlToPdf(manualPaymentInvoiceHtml($c), $abs)) {
        return syncpediaDocumentStorageRelativePath($abs);
    }
    return syncpediaDocumentStorageSavePdf('payment_invoices', $filename, manualPaymentInvoiceSimplePdf($c));
}

/** Download name: Invoice-{Student}-{InvoiceNo}.pdf */
function manualPaymentInvoiceDownloadName(array $c): string
{
    return 'Invoice-' . paymentLinkReceiptSafeCandidateSlug($c['customer_name']) . '-'
        . (preg_replace('/[^A-Za-z0-9_-]/', '_', $c['invoice_number']) ?? 'invoice') . '.pdf';
}

function manualPaymentInvoiceEmailHtml(array $c): string
{
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $hasPitch = $c['pitch'] > 0;
    $row = static fn (string $label, string $value, string $style = ''): string =>
        '<tr><td style="padding:8px 0;color:#64748b;">' . $label . '</td><td style="padding:8px 0;text-align:right;' . $style . '">' . $value . '</td></tr>';

    $rows = $row('Payment for', $h($c['course'] !== '' ? $c['course'] : 'Course fee'), 'font-weight:600;')
        . $row('Amount received', $h(manualPaymentInvoiceInr($c['amount'])), 'font-weight:700;font-size:18px;color:#15803d;')
        . $row('Paid on', $h($c['paid_on'] . ' · ' . $c['mode']))
        . $row('Installment', $h((string) $c['installment_no']));
    if ($hasPitch) {
        $rows .= $row('Total course fee', $h(manualPaymentInvoiceInr($c['pitch'])));
    }
    $rows .= $row('Total paid so far', $h(manualPaymentInvoiceInr($c['total_paid'])), 'font-weight:600;');
    if ($hasPitch) {
        $rows .= $c['remaining'] > 0.009
            ? $row('Remaining balance', $h(manualPaymentInvoiceInr($c['remaining'])), 'font-weight:700;color:#b45309;')
            : $row('Remaining balance', 'Fully paid', 'font-weight:700;color:#15803d;');
    }
    $rows .= $row('Invoice no.', $h($c['invoice_number']), 'font-family:monospace;');

    $balanceNote = '';
    if ($hasPitch && $c['remaining'] > 0.009) {
        $balanceNote = '<p style="margin:16px 0 0;padding:12px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;color:#92400e;">'
            . 'A balance of <strong>' . $h(manualPaymentInvoiceInr($c['remaining'])) . '</strong> is still due on your course fee.'
            . ($c['collected_by'] !== '' ? ' Please contact ' . $h($c['collected_by']) . ' to pay the rest.' : '')
            . '</p>';
    } elseif ($hasPitch) {
        $balanceNote = '<p style="margin:16px 0 0;padding:12px 14px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;color:#166534;">'
            . 'Your course fee is fully paid. Thank you!</p>';
    }

    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"></head><body style="margin:0;padding:0;background:#eceff1;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eceff1;"><tr><td align="center" style="padding:24px 12px;">'
        . '<table role="presentation" width="100%" style="max-width:520px;background:#fff;border-radius:8px;overflow:hidden;">'
        . '<tr><td style="background:#0f2318;padding:24px;font-family:Arial,Helvetica,sans-serif;color:#fff;text-align:center;">'
        . '<div style="font-size:20px;font-weight:700;">Payment received — thank you</div>'
        . '<div style="font-size:13px;margin-top:8px;opacity:0.9;">' . $h($c['org_name']) . '</div>'
        . '</td></tr>'
        . '<tr><td style="padding:28px;font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1e293b;">'
        . '<p style="margin:0 0 16px;">Dear ' . $h($c['customer_name']) . ',</p>'
        . '<p style="margin:0 0 16px;">We have received your payment of <strong>' . $h(manualPaymentInvoiceInr($c['amount'])) . '</strong>. Your invoice is attached to this email.</p>'
        . '<table style="width:100%;border-collapse:collapse;font-size:14px;">' . $rows . '</table>'
        . $balanceNote
        . '<p style="margin:20px 0 0;font-size:12px;color:#64748b;">Questions? Reply to this email or contact ' . $h(syncpediaSupportMailAddress()) . '</p>'
        . '</td></tr></table></td></tr></table></body></html>';
}

function manualPaymentInvoicePlain(array $c): string
{
    $t = "Dear {$c['customer_name']},\n\n"
        . 'We have received your payment of ' . manualPaymentInvoiceInr($c['amount']) . " on {$c['paid_on']} ({$c['mode']}).\n"
        . "Invoice number: {$c['invoice_number']}\n"
        . "Installment: {$c['installment_no']}\n";
    if ($c['pitch'] > 0) {
        $t .= 'Total course fee: ' . manualPaymentInvoiceInr($c['pitch']) . "\n";
    }
    $t .= 'Total paid so far: ' . manualPaymentInvoiceInr($c['total_paid']) . "\n";
    if ($c['pitch'] > 0) {
        $t .= $c['remaining'] > 0.009
            ? 'Remaining balance: ' . manualPaymentInvoiceInr($c['remaining']) . "\n"
            : "Remaining balance: fully paid\n";
    }
    return $t . "\nYour invoice PDF is attached.\n\nRegards,\n{$c['org_name']}";
}

/**
 * Email the invoice for one approved manual payment.
 *
 * Without $force a payment already emailed is skipped. A claim column stops two requests
 * (an approval and a "send past invoices" run, say) from emailing the same payment twice.
 *
 * @return array{ok: bool, skipped?: bool, reason?: string, email?: string, invoice_number?: string, error?: string}
 */
function manualPaymentInvoiceSend(PDO $db, string $paymentId, bool $force = false): array
{
    manualPaymentInvoiceEnsureSchema($db);
    $st = $db->prepare("
        SELECT mp.*, u.full_name AS submitted_by_name
        FROM manual_payments mp
        LEFT JOIN users u ON u.id = mp.submitted_by
        WHERE mp.id = ? LIMIT 1
    ");
    $st->execute([$paymentId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'not_found', 'error' => 'Payment not found'];
    }
    if ((string) ($row['status'] ?? '') !== 'approved') {
        return ['ok' => false, 'skipped' => true, 'reason' => 'not_approved', 'error' => 'Only approved payments get an invoice'];
    }
    if (!$force && !empty($row['invoice_sent_at'])) {
        return ['ok' => true, 'skipped' => true, 'reason' => 'already_sent', 'email' => (string) ($row['invoice_sent_to'] ?? '')];
    }
    $to = trim((string) ($row['customer_email'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $db->prepare('UPDATE manual_payments SET invoice_error = ? WHERE id = ?')
            ->execute(['No valid student email on this payment', $paymentId]);
        return ['ok' => false, 'skipped' => true, 'reason' => 'no_email', 'error' => 'No valid student email on this payment'];
    }

    $claimSql = "UPDATE manual_payments SET invoice_claimed_at = NOW()
        WHERE id = ? AND status = 'approved'
          AND (invoice_claimed_at IS NULL OR invoice_claimed_at < (NOW() - INTERVAL 10 MINUTE))"
        . ($force ? '' : ' AND invoice_sent_at IS NULL');
    $claim = $db->prepare($claimSql);
    $claim->execute([$paymentId]);
    if ($claim->rowCount() < 1) {
        return ['ok' => true, 'skipped' => true, 'reason' => 'in_progress_or_sent'];
    }

    $c = null;
    $send = ['ok' => false, 'error' => 'Invoice could not be generated'];
    $pdfPath = null;
    try {
        $c = manualPaymentInvoiceContext($db, $row);
        $pdfPath = manualPaymentInvoiceWritePdf($c);
        $attachments = [];
        $abs = $pdfPath !== null ? syncpediaDocumentStorageResolvePath($pdfPath) : null;
        if (is_string($abs) && is_file($abs)) {
            $attachments[] = ['path' => $abs, 'name' => manualPaymentInvoiceDownloadName($c)];
        }
        $subject = 'Payment received — ' . manualPaymentInvoiceInr($c['amount'])
            . ($c['pitch'] > 0 && $c['remaining'] > 0.009 ? ' · Balance ' . manualPaymentInvoiceInr($c['remaining']) : '')
            . ' (Invoice ' . $c['invoice_number'] . ')';
        syncpediaSetMailContext($c['org_id'] !== '' ? $c['org_id'] : null, 'payment_receipts');
        $send = syncpediaSendPaymentReceiptEmail($to, $subject, manualPaymentInvoiceEmailHtml($c), manualPaymentInvoicePlain($c), $attachments);
    } catch (Throwable $e) {
        error_log('[manual_invoice] ' . $paymentId . ': ' . $e->getMessage());
        $send = ['ok' => false, 'error' => 'Invoice email failed: ' . $e->getMessage()];
    }

    if (!empty($send['ok'])) {
        $db->prepare('UPDATE manual_payments
            SET invoice_sent_at = NOW(), invoice_sent_to = ?, invoice_number = ?, invoice_pdf_path = ?,
                invoice_error = NULL, invoice_claimed_at = NULL
            WHERE id = ?')
            ->execute([$to, $c['invoice_number'], $pdfPath, $paymentId]);
        return ['ok' => true, 'email' => $to, 'invoice_number' => $c['invoice_number']];
    }
    $err = substr(trim((string) ($send['error'] ?? 'Email failed')), 0, 480);
    $db->prepare('UPDATE manual_payments SET invoice_claimed_at = NULL, invoice_error = ?,
            invoice_number = COALESCE(invoice_number, ?), invoice_pdf_path = COALESCE(?, invoice_pdf_path)
        WHERE id = ?')
        ->execute([$err, is_array($c) ? $c['invoice_number'] : null, $pdfPath, $paymentId]);
    return ['ok' => false, 'email' => $to, 'error' => $err];
}

/** Rebuild the invoice PDF (latest figures) and stream it inline. Exits. */
function manualPaymentInvoiceStream(PDO $db, array $row): void
{
    manualPaymentInvoiceEnsureSchema($db);
    $c = manualPaymentInvoiceContext($db, $row);
    $path = manualPaymentInvoiceWritePdf($c);
    if ($path === null) {
        respond(['error' => 'Invoice could not be generated'], 500);
    }
    try {
        $db->prepare('UPDATE manual_payments SET invoice_number = COALESCE(invoice_number, ?), invoice_pdf_path = ? WHERE id = ?')
            ->execute([$c['invoice_number'], $path, (string) $row['id']]);
    } catch (Throwable $e) {
        error_log('[manual_invoice] save path: ' . $e->getMessage());
    }
    syncpediaDocumentStorageStreamPdf($path, manualPaymentInvoiceDownloadName($c), false);
}

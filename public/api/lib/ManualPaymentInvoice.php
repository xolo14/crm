<?php
// Library file: only included by other endpoints; a direct web request gets a 404.
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}
/**
 * Student invoice: one invoice per student (payment candidate), updated with every installment.
 *
 * The invoice number never changes for a student (INV-YYYY-XXXXXXXX from the candidate id).
 * Each time a payment comes in (manual payment approved, or a Razorpay payment link paid in
 * full or in part) the student gets a "payment received" email with the latest copy of that
 * invoice attached: every installment so far, course fee, total paid and remaining balance.
 *
 * Payments not tied to a candidate (old records) fall back to a single-payment invoice.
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
            error_log("[student_invoice] alter manual_payments.{$col}: " . $e->getMessage());
        }
    }
}

/** The student's one invoice number: INV-{year first seen}-{first 8 of candidate id}. Never changes. */
function studentInvoiceNumber(array $candidate): string
{
    $ts = strtotime((string) ($candidate['created_at'] ?? '')) ?: time();
    $hex = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($candidate['id'] ?? '')) ?? '', 0, 8));
    return 'INV-' . date('Y', $ts) . '-' . ($hex !== '' ? $hex : 'STUDENT');
}

/** Invoice number for an old manual payment with no candidate: MP-YYYYMMDD-XXXXXXXX. */
function manualPaymentInvoiceNumber(array $row): string
{
    $dateSrc = trim((string) ($row['paid_at'] ?? '')) ?: trim((string) ($row['created_at'] ?? ''));
    $ts = $dateSrc !== '' ? strtotime($dateSrc) : false;
    $hex = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($row['id'] ?? '')) ?? '', 0, 8));
    return 'MP-' . date('Ymd', $ts !== false ? $ts : time()) . '-' . ($hex !== '' ? $hex : 'PAYMENT');
}

function manualPaymentInvoiceInr(float $n): string
{
    return 'INR ' . manualPaymentInvoiceIndian($n);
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

function studentInvoiceLoadCandidate(PDO $db, string $candidateId): ?array
{
    $candidateId = trim($candidateId);
    if ($candidateId === '') {
        return null;
    }
    try {
        $st = $db->prepare('SELECT * FROM payment_candidates WHERE id = ? LIMIT 1');
        $st->execute([$candidateId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Everything the invoice and the email show.
 *
 * @param array|null $candidate payment_candidates row (null for old payments with no candidate)
 * @param array|null $p "this payment": kind (manual|link), manual_id, razorpay_payment_id, link_id,
 *                      amount, paid_at, mode, customer_name/email/phone, org_id, collected_by,
 *                      fallback_number, fallback_pitch, fallback_paid. Null = the latest payment.
 * @return array<string, mixed>
 */
function studentInvoiceContext(PDO $db, ?array $candidate, ?array $p): array
{
    $p = $p ?? [];
    $pitch = 0.0;
    $totalPaid = 0.0;
    $remaining = 0.0;
    $history = [];
    $course = '';
    $thisIdx = -1;

    if (is_array($candidate)) {
        $totals = paymentCandidatesComputeTotals($db, $candidate);
        $pitch = round((float) ($totals['pitch_price'] ?? 0), 2);
        $totalPaid = round((float) ($totals['total_paid'] ?? 0), 2);
        $remaining = round((float) ($totals['remaining'] ?? 0), 2);
        $kind = (string) ($p['kind'] ?? '');
        foreach (paymentCandidatesFetchInstallments($db, (string) $candidate['id']) as $inst) {
            $isManual = (string) ($inst['source'] ?? '') === 'manual';
            if ($isManual && strtolower(trim((string) ($inst['status'] ?? ''))) !== 'approved') {
                continue; // pending / rejected are not payments yet
            }
            $history[] = [
                'is_this' => false,
                'source' => $isManual ? 'manual' : 'link',
                'id' => (string) ($inst['id'] ?? ''),
                'rzp_id' => (string) ($inst['razorpay_payment_id'] ?? ''),
                'link_id' => (string) ($inst['razorpay_payment_link_id'] ?? ''),
                'date' => manualPaymentInvoiceDate((string) ($inst['paid_at'] ?? $inst['created_at'] ?? '')),
                'mode' => $isManual
                    ? manualPaymentInvoiceModeLabel((string) ($inst['payment_method'] ?? ''))
                    : 'Online (payment link)',
                'amount' => round((float) ($inst['amount'] ?? 0), 2),
            ];
        }
        foreach ($history as $i => $item) {
            if ($kind === 'manual' && $item['source'] === 'manual' && $item['id'] === (string) ($p['manual_id'] ?? '')) {
                $thisIdx = $i;
            } elseif ($kind === 'link' && $item['source'] === 'link') {
                $rzp = (string) ($p['razorpay_payment_id'] ?? '');
                if (($rzp !== '' && $item['rzp_id'] === $rzp)
                    || ($rzp === '' && $item['link_id'] === (string) ($p['link_id'] ?? ''))) {
                    $thisIdx = $i; // without a payment id, the link's latest installment
                }
            }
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

    if ($p !== [] && $thisIdx < 0) {
        // This payment is not in the ledger (no candidate, or not recorded yet): show it on its own.
        $history[] = [
            'is_this' => true,
            'source' => (string) ($p['kind'] ?? 'manual'),
            'date' => manualPaymentInvoiceDate((string) ($p['paid_at'] ?? '')),
            'mode' => (string) ($p['mode'] ?? '—'),
            'amount' => round((float) ($p['amount'] ?? 0), 2),
        ];
        $thisIdx = count($history) - 1;
        if (!is_array($candidate)) {
            $pitch = round((float) ($p['fallback_pitch'] ?? 0), 2);
            $totalPaid = round((float) ($p['fallback_paid'] ?? $p['amount'] ?? 0), 2);
            $remaining = $pitch > 0 ? round($pitch - $totalPaid, 2) : 0.0;
        }
    }
    if ($thisIdx < 0 && $history !== []) {
        $thisIdx = count($history) - 1; // viewing: highlight the latest payment
    }
    foreach ($history as $i => &$h) {
        $h['no'] = $i + 1;
        $h['is_this'] = $i === $thisIdx;
    }
    unset($h);
    $latest = $thisIdx >= 0 ? $history[$thisIdx] : ['amount' => 0.0, 'date' => '', 'mode' => '—', 'no' => 1];

    $orgId = trim((string) ($p['org_id'] ?? ($candidate['org_id'] ?? '')));
    $branding = paymentLinkReceiptOrgBranding($orgId !== '' ? $orgId : null);
    $logoUrl = '';
    if ($orgId !== '') {
        try {
            $st = $db->prepare('SELECT logo_url FROM organizations WHERE id = ? LIMIT 1');
            $st->execute([$orgId]);
            $logoUrl = trim((string) ($st->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $logoUrl = '';
        }
    }
    $collectedBy = trim((string) ($p['collected_by'] ?? ''));
    if ($collectedBy === '' && is_array($candidate) && !empty($candidate['owner_user_id'])) {
        try {
            $st = $db->prepare('SELECT full_name FROM users WHERE id = ? LIMIT 1');
            $st->execute([(string) $candidate['owner_user_id']]);
            $collectedBy = trim((string) ($st->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $collectedBy = '';
        }
    }

    return [
        'invoice_number' => is_array($candidate)
            ? studentInvoiceNumber($candidate)
            : (string) ($p['fallback_number'] ?? 'INV-PAYMENT'),
        'org_id' => $orgId,
        'org_name' => (string) ($branding['org_name'] ?? 'Syncpedia'),
        'logo_data_uri' => (string) ($branding['logo_data_uri'] ?? ''),
        'logo_url' => $logoUrl,
        'customer_name' => trim((string) ($p['customer_name'] ?? ($candidate['customer_name'] ?? ''))) ?: 'Student',
        'customer_email' => trim((string) ($p['customer_email'] ?? ($candidate['customer_email'] ?? ''))),
        'customer_phone' => trim((string) ($p['customer_phone'] ?? ($candidate['customer_phone'] ?? ''))),
        'course' => $course,
        'amount' => (float) $latest['amount'],
        'paid_on' => (string) $latest['date'],
        'mode' => (string) $latest['mode'],
        'installment_no' => (int) ($latest['no'] ?? 1),
        'pitch' => $pitch,
        'total_paid' => $totalPaid,
        'remaining' => $remaining,
        'history' => $history,
        'collected_by' => $collectedBy,
        'issued_on' => date('d M Y'),
    ];
}

/** Syncpedia brand colours (logo forest + lime), shared by the invoice PDF and email. */
function manualPaymentInvoiceColors(): array
{
    return [
        'forest' => '#00381F', 'deep' => '#00261A', 'lime' => '#A0F858', 'lime50' => '#F4FEEB',
        'mint' => '#E3F2E9', 'green' => '#13804E', 'ink' => '#0E1A14', 'muted' => '#5E6E66',
        'line' => '#E5ECE8', 'zebra' => '#F6F8F7', 'amberBg' => '#FFF8EB', 'amberLine' => '#FCD34D',
        'amberText' => '#92400E', 'amber' => '#B45309', 'footMuted' => '#9DB5A8',
    ];
}

/** 150000.5 → "1,50,000.50" (Indian grouping; paise only when non-zero). */
function manualPaymentInvoiceIndian(float $n): string
{
    $neg = $n < 0;
    $n = round(abs($n), 2);
    $int = sprintf('%.0f', floor($n));
    $paise = (int) round(($n - floor($n)) * 100);
    $last3 = substr($int, -3);
    $rest = substr($int, 0, -3);
    $out = $rest !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last3 : $last3;
    return ($neg ? '-' : '') . $out . ($paise > 0 ? '.' . str_pad((string) $paise, 2, '0', STR_PAD_LEFT) : '');
}

function manualPaymentInvoiceRupees(float $n): string
{
    return '₹' . manualPaymentInvoiceIndian($n);
}

/** PDF logo: the organisation's own logo, else the Syncpedia logo shipped with the site. */
function manualPaymentInvoicePdfLogo(array $c): string
{
    if (($c['logo_data_uri'] ?? '') !== '') {
        return (string) $c['logo_data_uri'];
    }
    foreach ([__DIR__ . '/../../logo.png', dirname(__DIR__, 3) . '/public/logo.png'] as $p) {
        if (is_file($p)) {
            $bin = @file_get_contents($p);
            if (is_string($bin) && $bin !== '') {
                return 'data:image/png;base64,' . base64_encode($bin);
            }
        }
    }
    return '';
}

/** Email logo must be a public https URL (mail apps block embedded data: images). */
function manualPaymentInvoiceEmailLogoUrl(array $c): string
{
    $raw = trim((string) ($c['logo_url'] ?? ''));
    if ($raw !== '' && preg_match('#^https?://#i', $raw)) {
        return $raw;
    }
    if ($raw !== '' && str_starts_with($raw, '/')) {
        return syncpediaCrmAppBaseUrl() . $raw;
    }
    return syncpediaMailBrandingLogoUrl() ?? (syncpediaCrmAppBaseUrl() . '/logo.png');
}

/** Invoice body rendered to PDF with Dompdf (tables only — Dompdf has no flexbox). */
function manualPaymentInvoiceHtml(array $c): string
{
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $k = manualPaymentInvoiceColors();
    $amt = static fn (float $n): string => manualPaymentInvoiceIndian($n);
    $logo = manualPaymentInvoicePdfLogo($c);
    $logoCell = $logo !== ''
        ? '<div style="background:#ffffff;padding:6px 8px;display:inline-block;"><img src="' . $h($logo) . '" alt="" style="height:46px;max-width:170px;"/></div>'
        : '<span style="color:#ffffff;font-size:18px;font-weight:bold;">' . $h($c['org_name']) . '</span>';
    $hasPitch = $c['pitch'] > 0;
    $due = $hasPitch && $c['remaining'] > 0.009;
    $th = 'background:' . $k['forest'] . ';color:#ffffff;padding:8px 10px;font-size:9px;letter-spacing:1px;font-weight:bold;';
    $td = 'padding:8px 10px;font-size:11px;color:' . $k['ink'] . ';border-bottom:1px solid ' . $k['line'] . ';';
    $label = 'font-size:9px;letter-spacing:1px;color:' . $k['muted'] . ';font-weight:bold;';

    $summary = '<tr><td style="' . $td . 'font-weight:bold;color:' . $k['forest'] . ';">Amount received (this payment)</td>'
        . '<td style="' . $td . 'text-align:right;font-weight:bold;color:' . $k['forest'] . ';">' . $h($amt($c['amount'])) . '</td></tr>';
    if ($hasPitch) {
        $summary .= '<tr><td style="' . $td . 'background:' . $k['zebra'] . ';">Total course fee</td><td style="' . $td . 'background:' . $k['zebra'] . ';text-align:right;">' . $h($amt($c['pitch'])) . '</td></tr>';
    }
    $summary .= '<tr><td style="' . $td . '">Total paid to date</td><td style="' . $td . 'text-align:right;">' . $h($amt($c['total_paid'])) . '</td></tr>';

    $balanceBox = '';
    if ($hasPitch) {
        $bg = $due ? $k['amberBg'] : $k['lime50'];
        $bd = $due ? $k['amberLine'] : $k['lime'];
        $balanceBox = '<table width="100%" cellpadding="0" cellspacing="0" style="margin-top:10px;background:' . $bg . ';border:1px solid ' . $bd . ';"><tr>'
            . '<td style="padding:11px 14px;font-size:11px;font-weight:bold;letter-spacing:1px;color:' . ($due ? $k['amberText'] : $k['forest']) . ';">' . ($due ? 'BALANCE DUE' : 'FULLY PAID') . '</td>'
            . '<td style="padding:11px 14px;text-align:right;font-size:16px;font-weight:bold;color:' . ($due ? $k['amber'] : $k['green']) . ';">INR ' . $h($amt(max(0, $c['remaining']))) . '</td>'
            . '</tr></table>';
    }

    $historyRows = '';
    foreach ($c['history'] as $p) {
        $style = $p['is_this'] ? 'background:' . $k['lime50'] . ';font-weight:bold;color:' . $k['forest'] . ';' : '';
        $historyRows .= '<tr>'
            . '<td style="' . $td . $style . '">' . $h((string) $p['no']) . '</td>'
            . '<td style="' . $td . $style . '">' . $h($p['date']) . '</td>'
            . '<td style="' . $td . $style . '">' . $h($p['mode']) . ($p['is_this'] ? ' (this payment)' : '') . '</td>'
            . '<td style="' . $td . $style . 'text-align:right;">' . $h($amt($p['amount'])) . '</td></tr>';
    }

    return '<div style="font-family:DejaVu Sans,sans-serif;color:' . $k['ink'] . ';">'
        . '<table width="100%" cellpadding="0" cellspacing="0" style="background:' . $k['forest'] . ';"><tr>'
        . '<td style="padding:20px 26px;vertical-align:middle;">' . $logoCell . '</td>'
        . '<td style="padding:20px 26px;vertical-align:middle;text-align:right;">'
        . '<div style="color:' . $k['lime'] . ';font-size:22px;font-weight:bold;letter-spacing:3px;">INVOICE</div>'
        . '<div style="color:#ffffff;font-family:DejaVu Sans Mono,monospace;font-size:11px;margin-top:4px;">' . $h($c['invoice_number']) . '</div>'
        . '<div style="color:' . $k['footMuted'] . ';font-size:10px;margin-top:2px;">Issued ' . $h($c['issued_on']) . '</div>'
        . '</td></tr></table>'
        . '<div style="height:5px;background:' . $k['lime'] . ';font-size:0;line-height:0;">&nbsp;</div>'

        . '<table width="100%" cellpadding="0" cellspacing="0" style="margin-top:18px;"><tr>'
        . '<td style="padding:0 26px;vertical-align:top;width:55%;"><div style="' . $label . '">BILLED TO</div>'
        . '<div style="font-size:13px;font-weight:bold;margin-top:5px;">' . $h($c['customer_name']) . '</div>'
        . '<div style="font-size:11px;color:' . $k['muted'] . ';line-height:1.6;">' . $h($c['customer_email'])
        . ($c['customer_phone'] !== '' ? '<br/>' . $h($c['customer_phone']) : '') . '</div></td>'
        . '<td style="padding:0 26px 0 0;vertical-align:top;"><div style="' . $label . '">PAYMENT</div>'
        . '<div style="font-size:11px;line-height:1.8;margin-top:5px;">Paid on: ' . $h($c['paid_on']) . '<br/>Mode: ' . $h($c['mode'])
        . '<br/>Installment: ' . $h((string) $c['installment_no'])
        . ($c['course'] !== '' ? '<br/>Course: ' . $h($c['course']) : '') . '</div></td>'
        . '</tr></table>'

        . '<div style="margin:18px 26px 0;"><table width="100%" cellpadding="0" cellspacing="0">'
        . '<tr><td style="' . $th . '">SUMMARY</td><td style="' . $th . 'text-align:right;">AMOUNT (INR)</td></tr>'
        . $summary . '</table>' . $balanceBox . '</div>'

        . '<div style="margin:20px 26px 0;"><div style="' . $label . 'margin-bottom:6px;">PAYMENT HISTORY</div>'
        . '<table width="100%" cellpadding="0" cellspacing="0" style="border:1px solid ' . $k['line'] . ';">'
        . '<tr><td style="' . $th . '">#</td><td style="' . $th . '">DATE</td><td style="' . $th . '">MODE</td><td style="' . $th . 'text-align:right;">AMOUNT (INR)</td></tr>'
        . $historyRows . '</table></div>'

        . '<div style="margin:22px 26px 0;padding-top:12px;border-top:1px solid ' . $k['line'] . ';font-size:10px;color:' . $k['muted'] . ';">'
        . 'Issued by ' . $h($c['org_name']) . ' for payments received and recorded in Syncpedia CRM'
        . ($c['collected_by'] !== '' ? ' (collected by ' . $h($c['collected_by']) . ')' : '')
        . '. This is a computer-generated receipt.</div>'
        . '<table width="100%" cellpadding="0" cellspacing="0" style="margin-top:16px;background:' . $k['deep'] . ';"><tr>'
        . '<td style="padding:9px 26px;color:' . $k['lime'] . ';font-size:9px;letter-spacing:2px;">SKILLS · OPPORTUNITIES · PEOPLE</td>'
        . '<td style="padding:9px 26px;color:' . $k['footMuted'] . ';font-size:9px;text-align:right;">' . $h(syncpediaSupportMailAddress()) . '</td>'
        . '</tr></table>'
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

function manualPaymentInvoiceEmailHtml(array $c): string
{
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $k = manualPaymentInvoiceColors();
    $rs = static fn (float $n): string => manualPaymentInvoiceRupees($n);
    $font = 'font-family:Arial,Helvetica,sans-serif;';
    $hasPitch = $c['pitch'] > 0;
    $due = $hasPitch && $c['remaining'] > 0.009;
    $pct = $hasPitch ? max(0, min(100, (int) round($c['total_paid'] / $c['pitch'] * 100))) : 100;
    $first = trim((string) strtok($c['customer_name'], ' ')) ?: $c['customer_name'];

    $tile = static function (string $label, string $value, string $tone) use ($k, $h, $font): string {
        $bg = $tone === 'amber' ? $k['amberBg'] : ($tone === 'ok' ? $k['lime50'] : $k['zebra']);
        $fg = $tone === 'amber' ? $k['amber'] : ($tone === 'ok' ? $k['green'] : $k['ink']);
        return '<td width="33%" style="' . $font . 'padding:12px;background:' . $bg . ';border-radius:8px;">'
            . '<div style="font-size:10px;letter-spacing:1px;color:' . $k['muted'] . ';">' . $label . '</div>'
            . '<div style="font-size:17px;font-weight:bold;color:' . $fg . ';margin-top:4px;">' . $h($value) . '</div></td>';
    };
    $row = static function (string $label, string $valueHtml) use ($k, $font): string {
        return '<tr><td style="' . $font . 'padding:9px 0;font-size:13px;color:' . $k['muted'] . ';border-bottom:1px solid #EEF2EF;">' . $label . '</td>'
            . '<td align="right" style="' . $font . 'padding:9px 0;font-size:13px;color:' . $k['ink'] . ';border-bottom:1px solid #EEF2EF;">' . $valueHtml . '</td></tr>';
    };

    $progress = '';
    $tiles = '';
    if ($hasPitch) {
        $bar = '';
        if ($pct > 0) {
            $bar .= '<td width="' . $pct . '%" style="background:' . $k['green'] . ';height:10px;font-size:0;line-height:0;">&nbsp;</td>';
        }
        if ($pct < 100) {
            $bar .= '<td style="background:' . $k['mint'] . ';height:10px;font-size:0;line-height:0;">&nbsp;</td>';
        }
        $progress = '<tr><td style="padding:18px 24px 4px;">'
            . '<table width="100%" cellpadding="0" cellspacing="0"><tr>'
            . '<td style="' . $font . 'font-size:12px;color:' . $k['muted'] . ';padding-bottom:6px;">Course fee paid</td>'
            . '<td align="right" style="' . $font . 'font-size:12px;font-weight:bold;color:' . $k['ink'] . ';padding-bottom:6px;">' . $pct . '%</td></tr></table>'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="border-radius:999px;overflow:hidden;"><tr>' . $bar . '</tr></table>'
            . '</td></tr>';
        $tiles = '<tr><td style="padding:8px 16px 0;"><table width="100%" cellpadding="0" cellspacing="8"><tr>'
            . $tile('COURSE FEE', $rs($c['pitch']), '')
            . $tile('PAID SO FAR', $rs($c['total_paid']), 'ok')
            . ($due ? $tile('REMAINING', $rs($c['remaining']), 'amber') : $tile('REMAINING', 'Nil', 'ok'))
            . '</tr></table></td></tr>';
    } else {
        $tiles = '<tr><td style="padding:8px 16px 0;"><table width="100%" cellpadding="0" cellspacing="8"><tr>'
            . $tile('PAID SO FAR', $rs($c['total_paid']), 'ok') . '</tr></table></td></tr>';
    }

    $note = '';
    if ($due) {
        $note = '<tr><td style="padding:10px 24px 0;"><div style="' . $font . 'padding:12px 14px;background:' . $k['amberBg'] . ';border-left:4px solid #F59E0B;color:' . $k['amberText'] . ';font-size:13px;">'
            . '<b>' . $h($rs($c['remaining'])) . '</b> is still due on your course fee. '
            . ($c['collected_by'] !== '' ? 'Please contact ' . $h($c['collected_by']) . ' for your next installment.' : 'Your counsellor will help you with the next installment.')
            . '</div></td></tr>';
    } elseif ($hasPitch) {
        $note = '<tr><td style="padding:10px 24px 0;"><div style="' . $font . 'padding:12px 14px;background:' . $k['lime50'] . ';border-left:4px solid ' . $k['lime'] . ';color:' . $k['forest'] . ';font-size:13px;font-weight:bold;">'
            . 'Your course fee is fully paid. Thank you!</div></td></tr>';
    }

    $details = $row('Payment for', $h($c['course'] !== '' ? $c['course'] : 'Course fee'))
        . $row('Invoice no.', '<span style="font-family:Consolas,monospace;font-size:12px;">' . $h($c['invoice_number']) . '</span>')
        . $row('Billed to', $h($c['customer_name']));

    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"/><title>Payment receipt</title></head>'
        . '<body style="margin:0;padding:0;background:#EEF3EF;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#EEF3EF;"><tr><td align="center" style="padding:24px 10px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:540px;background:#ffffff;border-radius:10px;overflow:hidden;">'
        // Header: logo on a white tile, "PAYMENT RECEIPT" in lime, lime stripe.
        . '<tr><td style="background:' . $k['forest'] . ';padding:16px 22px;"><table width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td><div style="display:inline-block;background:#ffffff;border-radius:6px;padding:6px 8px;">'
        . '<img src="' . $h(manualPaymentInvoiceEmailLogoUrl($c)) . '" alt="' . $h($c['org_name']) . '" height="40" style="display:block;height:40px;width:auto;border:0;"/></div></td>'
        . '<td align="right" style="' . $font . 'color:' . $k['lime'] . ';font-size:11px;letter-spacing:2px;font-weight:bold;">PAYMENT RECEIPT</td>'
        . '</tr></table></td></tr>'
        . '<tr><td style="background:' . $k['lime'] . ';height:4px;font-size:0;line-height:0;">&nbsp;</td></tr>'
        // Hero: tick, greeting, amount, installment chip.
        . '<tr><td align="center" style="' . $font . 'padding:26px 24px 6px;">'
        . '<table cellpadding="0" cellspacing="0" style="margin:0 auto 10px;"><tr><td width="44" height="44" align="center" style="background:' . $k['lime'] . ';border-radius:22px;color:' . $k['forest'] . ';font-size:24px;font-weight:bold;">&#10003;</td></tr></table>'
        . '<div style="font-size:14px;color:' . $k['muted'] . ';">Hi ' . $h($first) . ', we received your payment</div>'
        . '<div style="font-size:34px;font-weight:bold;color:' . $k['forest'] . ';margin:6px 0 8px;">' . $h($rs($c['amount'])) . '</div>'
        . '<span style="display:inline-block;background:' . $k['mint'] . ';color:' . $k['forest'] . ';font-size:12px;padding:5px 12px;border-radius:999px;">'
        . 'Installment ' . $h((string) $c['installment_no']) . ' · ' . $h($c['mode']) . ' · ' . $h($c['paid_on']) . '</span>'
        . '</td></tr>'
        . $progress
        . $tiles
        . $note
        . '<tr><td style="padding:14px 24px 6px;"><table width="100%" cellpadding="0" cellspacing="0">' . $details . '</table></td></tr>'
        . '<tr><td style="' . $font . 'padding:8px 24px 22px;font-size:12px;color:' . $k['muted'] . ';">Your updated invoice PDF is attached. Questions? Just reply to this email.</td></tr>'
        // Footer.
        . '<tr><td align="center" style="' . $font . 'background:' . $k['deep'] . ';padding:16px 22px;">'
        . '<div style="color:#ffffff;font-size:13px;font-weight:bold;">' . $h($c['org_name']) . '</div>'
        . '<div style="color:' . $k['lime'] . ';font-size:11px;letter-spacing:2px;margin-top:4px;">SKILLS · OPPORTUNITIES · PEOPLE</div>'
        . '<div style="color:' . $k['footMuted'] . ';font-size:11px;margin-top:6px;">' . $h(syncpediaSupportMailAddress()) . '</div>'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** Build and store the student's invoice PDF (overwrites the previous copy). Returns the stored path. */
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

function manualPaymentInvoiceSubject(array $c): string
{
    $tail = '';
    if ($c['pitch'] > 0) {
        $tail = $c['remaining'] > 0.009 ? ' · Balance ' . manualPaymentInvoiceRupees($c['remaining']) : ' · Fully paid';
    }
    return 'Payment received: ' . manualPaymentInvoiceRupees($c['amount']) . $tail . ' (Invoice ' . $c['invoice_number'] . ')';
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
    return $t . "\nYour updated invoice PDF is attached.\n\nRegards,\n{$c['org_name']}";
}

/**
 * Write the PDF and build the email for a context.
 *
 * @return array{pdf_path: ?string, subject: string, html: string, plain: string, attachments: list<array{path: string, name: string}>}
 */
function studentInvoiceBuildMail(array $c): array
{
    $pdfPath = manualPaymentInvoiceWritePdf($c);
    $attachments = [];
    $abs = $pdfPath !== null ? syncpediaDocumentStorageResolvePath($pdfPath) : null;
    if (is_string($abs) && is_file($abs)) {
        $attachments[] = ['path' => $abs, 'name' => manualPaymentInvoiceDownloadName($c)];
    }
    return [
        'pdf_path' => $pdfPath,
        'subject' => manualPaymentInvoiceSubject($c),
        'html' => manualPaymentInvoiceEmailHtml($c),
        'plain' => manualPaymentInvoicePlain($c),
        'attachments' => $attachments,
    ];
}

/** Context for one manual payment row (joined with submitted_by_name). */
function manualPaymentInvoiceContextForRow(PDO $db, array $row): array
{
    $candidate = studentInvoiceLoadCandidate($db, (string) ($row['candidate_id'] ?? ''));
    return studentInvoiceContext($db, $candidate, [
        'kind' => 'manual',
        'manual_id' => (string) ($row['id'] ?? ''),
        'amount' => (float) ($row['amount'] ?? 0),
        // The date entered when the payment was uploaded; the upload time if none. Never the approval date.
        'paid_at' => trim((string) ($row['paid_at'] ?? '')) ?: (string) ($row['created_at'] ?? ''),
        'mode' => manualPaymentInvoiceModeLabel((string) ($row['payment_method'] ?? '')),
        'customer_name' => (string) ($row['customer_name'] ?? ''),
        'customer_email' => (string) ($row['customer_email'] ?? ''),
        'customer_phone' => (string) ($row['customer_phone'] ?? ''),
        'org_id' => (string) ($row['org_id'] ?? ''),
        'collected_by' => (string) ($row['submitted_by_name'] ?? ''),
        'fallback_number' => manualPaymentInvoiceNumber($row),
        'fallback_paid' => (float) ($row['amount'] ?? 0),
    ]);
}

/**
 * Email the student their updated invoice for one approved manual payment.
 *
 * Without $force a payment already emailed is skipped. A claim column stops two requests
 * from emailing the same payment twice.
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
    $mail = null;
    $send = ['ok' => false, 'error' => 'Invoice could not be generated'];
    try {
        $c = manualPaymentInvoiceContextForRow($db, $row);
        $mail = studentInvoiceBuildMail($c);
        syncpediaSetMailContext($c['org_id'] !== '' ? $c['org_id'] : null, 'payment_receipts');
        $send = syncpediaSendPaymentReceiptEmail($to, $mail['subject'], $mail['html'], $mail['plain'], $mail['attachments']);
    } catch (Throwable $e) {
        error_log('[student_invoice] manual ' . $paymentId . ': ' . $e->getMessage());
        $send = ['ok' => false, 'error' => 'Invoice email failed: ' . $e->getMessage()];
    }
    $pdfPath = is_array($mail) ? $mail['pdf_path'] : null;

    if (!empty($send['ok'])) {
        $db->prepare('UPDATE manual_payments
            SET invoice_sent_at = NOW(), invoice_sent_to = ?, invoice_number = ?, invoice_pdf_path = ?,
                invoice_error = NULL, invoice_claimed_at = NULL
            WHERE id = ?')
            ->execute([$to, $c['invoice_number'], $pdfPath, $paymentId]);
        return ['ok' => true, 'email' => $to, 'invoice_number' => $c['invoice_number']];
    }
    $err = substr(trim((string) ($send['error'] ?? 'Email failed')), 0, 480);
    $db->prepare('UPDATE manual_payments SET invoice_claimed_at = NULL, invoice_error = ? WHERE id = ?')
        ->execute([$err, $paymentId]);
    return ['ok' => false, 'email' => $to, 'error' => $err];
}

/**
 * Receipt email + updated student invoice for a Razorpay payment link payment.
 * Called from paymentLinkDeliverReceipt after it has claimed the send.
 *
 * @return array{invoice_number: string, pdf_path: ?string, subject: string, html: string, plain: string, attachments: list<array{path: string, name: string}>}
 */
function studentInvoiceBuildForLinkPayment(
    array $linkRow,
    float $amountThisRupees,
    float $cumulativeRupees,
    float $linkTotalRupees,
    string $paymentId,
    ?array $paymentEntity,
    string $fallbackNumber,
): array {
    $db = paymentLinksDb();
    $candidate = studentInvoiceLoadCandidate($db, (string) ($linkRow['candidate_id'] ?? ''));
    $notes = json_decode((string) ($linkRow['notes'] ?? '{}'), true);
    $paidAt = is_array($paymentEntity) && !empty($paymentEntity['created_at'])
        ? date('Y-m-d H:i:s', (int) $paymentEntity['created_at'])
        : date('Y-m-d H:i:s');
    $c = studentInvoiceContext($db, $candidate, [
        'kind' => 'link',
        'razorpay_payment_id' => $paymentId,
        'link_id' => (string) ($linkRow['razorpay_payment_link_id'] ?? ''),
        'amount' => $amountThisRupees,
        'paid_at' => $paidAt,
        'mode' => 'Online (payment link)',
        'customer_name' => (string) ($linkRow['customer_name'] ?? ''),
        'customer_email' => (string) ($linkRow['customer_email'] ?? ''),
        'customer_phone' => (string) ($linkRow['customer_phone'] ?? ''),
        'org_id' => (string) ($linkRow['org_id'] ?? ''),
        'collected_by' => is_array($notes) ? (string) ($notes['salesperson_name'] ?? '') : '',
        'fallback_number' => $fallbackNumber,
        'fallback_pitch' => $linkTotalRupees,
        'fallback_paid' => $cumulativeRupees,
    ]);
    // This email is about the payment that just arrived, whatever the ledger's row says.
    $c['amount'] = $amountThisRupees;
    // No course on the lead: show what the payment link was for (its description), as receipts did before.
    if ($c['course'] === '') {
        $c['course'] = trim((string) ($linkRow['description'] ?? ''));
    }
    return array_merge(['invoice_number' => $c['invoice_number']], studentInvoiceBuildMail($c));
}

/** Rebuild a student's invoice (latest figures) and stream it inline. Exits. */
function studentInvoiceStream(PDO $db, array $candidate): void
{
    $c = studentInvoiceContext($db, $candidate, null);
    $path = manualPaymentInvoiceWritePdf($c);
    if ($path === null) {
        respond(['error' => 'Invoice could not be generated'], 500);
    }
    syncpediaDocumentStorageStreamPdf($path, manualPaymentInvoiceDownloadName($c), false);
}

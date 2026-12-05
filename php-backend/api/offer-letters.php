<?php
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/document_storage.php';
cors();

$db = (new Database())->getConnection();
offerLettersEnsurePdfPathColumn($db);
try {
    if (!syncpediaColumnExists($db, 'offer_letter_templates', 'mail_json')) {
        $db->exec('ALTER TABLE offer_letter_templates ADD COLUMN mail_json JSON DEFAULT NULL');
    }
} catch (Throwable $e) {
    /* ignore */
}
$tokenData = verifyToken();
// Organizations → Features: refuse when this module is switched off for the org.
syncpediaRequireOrgFeature($db, $tokenData, ['offer_letters'], true); // writes only: Form Management doc forms read the templates
$method = $_SERVER['REQUEST_METHOD'];
$userId = $tokenData['user_id'];
$role = $tokenData['role'];

/** Org/super_admin/manager always; operational_manager when page grant on; HR when enabled. */
function offerLettersRequireCallerAccess(PDO $db, array $tokenData): void {
    $role = syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? ''));
    if (in_array($role, ['super_admin', 'org'], true)) {
        return;
    }
    if ($role === 'manager' || $role === 'operational_manager' || $role === 'hr') {
        ensureUsersPageAccessColumn($db);
        try {
            $st = $db->prepare('SELECT role, page_access_json FROM users WHERE id = ? LIMIT 1');
            $st->execute([(string) ($tokenData['user_id'] ?? '')]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: ['role' => $role, 'page_access_json' => null];
        } catch (Throwable $e) {
            $row = ['role' => $role, 'page_access_json' => null];
        }
        if (userCanAccessOfferLettersPage($tokenData, is_array($row) ? $row : null)) {
            return;
        }
    }
    respond(['error' => 'Forbidden — Offer Letters access is disabled for this account'], 403);
}

/** Roles allowed for template CRUD / send after offerLettersRequireCallerAccess. */
function offerLettersMutatorRoles(): array
{
    return ['admin', 'super_admin', 'manager', 'org', 'hr', 'operational_manager'];
}

offerLettersRequireCallerAccess($db, $tokenData);

function offerLetterStorageDir(): string {
    return syncpediaDocumentStorageDir('offer_letters');
}

function offerLettersEnsurePdfPathColumn(PDO $db): void {
    syncpediaDocumentEnsureColumn($db, 'offer_letters_sent', 'pdf_path', 'TEXT DEFAULT NULL');
    syncpediaDocumentEnsureColumn($db, 'offer_letters_sent', 'gcs_object', 'TEXT DEFAULT NULL');
}

/** Absolute filesystem path for the saved PDF (one file per sent-letter id). */
function offerLetterPdfFilePath(string $id): string {
    $safe = preg_replace('/[^a-f0-9\-]/i', '', $id);
    if ($safe === '') {
        $safe = 'unknown';
    }
    return offerLetterStorageDir() . DIRECTORY_SEPARATOR . $safe . '.pdf';
}

function offerLetterPublicPdfUrl(string $id): string {
    return '/api/offer-letters.php?action=pdf&id=' . rawurlencode($id);
}

/** Delete local + GCS PDF files for a sent-letter row. */
function offerLettersDeleteStoredPdfs(array $row): void
{
    $id = trim((string) ($row['id'] ?? ''));
    $gcs = trim((string) ($row['gcs_object'] ?? ''));
    $path = trim((string) ($row['pdf_path'] ?? ''));
    if (function_exists('syncpediaDocumentStorageDeleteLocalAndGcs')) {
        syncpediaDocumentStorageDeleteLocalAndGcs($path !== '' ? $path : null, $gcs !== '' ? $gcs : null);
    } elseif ($path !== '' && function_exists('syncpediaDocumentStorageDeleteLocal')) {
        syncpediaDocumentStorageDeleteLocal($path);
    }
    if ($id !== '') {
        $legacy = offerLetterPdfFilePath($id);
        if (is_file($legacy)) {
            @unlink($legacy);
        }
    }
}

/** Remove a sent letter row, its PDFs, and issued docs that point at the same PDF URL. */
function offerLettersPurgeSentRecord(PDO $db, array $tokenData, string $id): bool
{
    $id = trim($id);
    if ($id === '') {
        return false;
    }
    offerLettersEnsurePdfPathColumn($db);
    $org = orgFilter($tokenData, 'ols');
    $params = array_merge([$id], $org['params']);
    $stmt = $db->prepare("SELECT ols.id, ols.pdf_path, ols.gcs_object, ols.pdf_url FROM offer_letters_sent ols WHERE ols.id = ? AND {$org['where']} LIMIT 1");
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return false;
    }
    offerLettersDeleteStoredPdfs($row);
    $del = $db->prepare("DELETE FROM offer_letters_sent ols WHERE ols.id = ? AND {$org['where']}");
    $del->execute($params);
    try {
        $issuedOrg = orgFilter($tokenData, '');
        $sql = 'DELETE FROM doc_issued_documents WHERE (pdf_url LIKE ? OR pdf_url LIKE ?) AND ' . $issuedOrg['where'];
        $likeA = '%offer-letters.php%id=' . $id . '%';
        $likeB = '%offer-letters.php%id=' . rawurlencode($id) . '%';
        $db->prepare($sql)->execute(array_merge([$likeA, $likeB], $issuedOrg['params']));
    } catch (Throwable $e) {
        error_log('[offer-letters] issued cascade delete: ' . $e->getMessage());
    }
    return true;
}

/** Org-scoped access for offer letter templates (sent letters already use orgFilter). */
/**
 * Templates are shared org-wide: every HR / manager / admin in the org sees all of them,
 * whoever created them. Pass the DB so the org resolves from the user record when the
 * token itself carries no org_id (HR portal logins).
 */
function offerLetterTemplateOrgFilter($tokenData, string $tableAlias = 't'): array {
    global $db;
    return orgFilter($tokenData, $tableAlias, $db instanceof PDO ? $db : null);
}

function offerLettersFetchTemplateInScope(PDO $db, $tokenData, string $id): ?array {
    $org = offerLetterTemplateOrgFilter($tokenData, '');
    $params = array_merge([$id], $org['params']);
    $stmt = $db->prepare("SELECT * FROM offer_letter_templates WHERE id = ? AND {$org['where']} LIMIT 1");
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * Render HTML to PDF on disk using Dompdf (composer install in php-backend).
 * Returns false if vendor/autoload is missing or rendering fails.
 */
/** Composer autoload next to api/, or sibling php-backend when deployed from public/api. */
function offerLetterAutoloadPath(): ?string {
    $candidates = [
        __DIR__ . '/../vendor/autoload.php',                    // public/vendor (Hostinger public_html/vendor)
        __DIR__ . '/../../vendor/autoload.php',                 // site-root/vendor
        __DIR__ . '/../../php-backend/vendor/autoload.php',
        __DIR__ . '/../../../php-backend/vendor/autoload.php',
    ];
    foreach ($candidates as $p) {
        if (is_file($p)) {
            return $p;
        }
    }
    return null;
}

/**
 * Split multi-page offer templates (full HTML docs joined by <!-- PAGE_BREAK -->)
 * into one printable document Dompdf can paginate.
 */
function offerLetterNormalizeMultiPageHtml(string $html): string {
    $parts = preg_split('/<!--\s*PAGE_BREAK\s*-->/i', $html) ?: [];
    $pages = [];
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part !== '') {
            $pages[] = $part;
        }
    }
    if (count($pages) <= 1) {
        return $html;
    }

    $styleChunks = [];
    $sections = [];
    foreach ($pages as $i => $page) {
        if (preg_match_all('/<style[^>]*>([\s\S]*?)<\/style>/i', $page, $sm)) {
            foreach ($sm[1] as $css) {
                $css = trim((string) $css);
                if ($css !== '') {
                    $styleChunks[$css] = true;
                }
            }
        }
        $body = $page;
        if (preg_match('/<body[^>]*>([\s\S]*?)<\/body>/i', $page, $bm)) {
            $body = $bm[1];
        }
        $break = $i < count($pages) - 1 ? 'page-break-after: always;' : 'page-break-after: auto;';
        $sections[] = '<div class="offer-print-page" style="width:210mm;height:297mm;position:relative;overflow:hidden;margin:0;background:#fff;'
            . $break . '">' . $body . '</div>';
    }

    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
        . '@page{size:A4;margin:0;} html,body{margin:0;padding:0;}'
        . implode("\n", array_keys($styleChunks))
        . '</style></head><body>'
        . implode("\n", $sections)
        . '</body></html>';
}

/** Drop <img class="letterhead-bg"> with no image (empty src or an unfilled {{placeholder}}): Dompdf draws a broken-image icon for it. */
function offerLetterStripEmptyLetterheadImages(string $html): string
{
    $out = preg_replace_callback('/<img\b[^>]*>/i', static function (array $m): string {
        $tag = $m[0];
        if (!preg_match('/\bclass\s*=\s*["\'][^"\']*\bletterhead-bg\b/i', $tag)) {
            return $tag;
        }
        $src = '';
        if (preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/is', $tag, $sm)) {
            $src = trim($sm[2]);
        }
        return ($src === '' || preg_match('/^\{\{[^}]*\}\}$/', $src)) ? '' : $tag;
    }, $html);
    return is_string($out) ? $out : $html;
}

/**
 * @return array{ok:bool,error?:string}
 */
function offerLetterRenderHtmlToPdf(string $html, string $destAbsPath): array {
    $dir = dirname($destAbsPath);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Cannot create storage/offer_letters — check folder permissions'];
    }
    if (!is_writable($dir)) {
        return ['ok' => false, 'error' => 'storage/offer_letters is not writable'];
    }

    $autoload = offerLetterAutoloadPath();
    if ($autoload === null) {
        return [
            'ok' => false,
            'error' => 'Dompdf not installed. On Hostinger SSH run: cd php-backend && sh install-vendor.sh — or send pdf_base64 from the browser.',
        ];
    }
    require_once $autoload;
    if (!class_exists(\Dompdf\Dompdf::class)) {
        return [
            'ok' => false,
            'error' => 'Dompdf package missing in vendor/. Run composer install in php-backend and upload vendor/, or send pdf_base64 from the browser.',
        ];
    }
    try {
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $base = realpath(__DIR__ . '/../');
        if (is_string($base) && $base !== '') {
            $options->setChroot($base);
        }
        $dompdf = new \Dompdf\Dompdf($options);
        $wrapped = offerLetterNormalizeMultiPageHtml(offerLetterStripEmptyLetterheadImages($html));
        if (stripos($wrapped, '<html') === false) {
            $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family: DejaVu Sans, sans-serif; font-size: 12px;}</style></head><body>'
                . $wrapped . '</body></html>';
        }
        $dompdf->loadHtml($wrapped, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $out = $dompdf->output();
        if ($out === false || $out === '') {
            return ['ok' => false, 'error' => 'Dompdf produced an empty PDF'];
        }
        if (@file_put_contents($destAbsPath, $out) === false) {
            return ['ok' => false, 'error' => 'Could not write PDF file to storage'];
        }
        return ['ok' => true];
    } catch (Throwable $e) {
        error_log('offerLetterRenderHtmlToPdf: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'PDF render failed: ' . $e->getMessage()];
    }
}

/**
 * Persist a client-generated PDF (base64, with or without data-URL prefix).
 *
 * @return array{ok:bool,error?:string,bytes?:string}
 */
function offerLetterPersistPdfBase64(string $raw, string $destAbsPath): array {
    $decoded = syncpediaDecodePdfBase64($raw);
    if (empty($decoded['ok']) || empty($decoded['bytes'])) {
        return ['ok' => false, 'error' => $decoded['error'] ?? 'Invalid pdf_base64'];
    }
    $bin = (string) $decoded['bytes'];
    $dir = dirname($destAbsPath);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Cannot create storage/offer_letters'];
    }
    if (@file_put_contents($destAbsPath, $bin) === false) {
        return ['ok' => false, 'error' => 'Could not write PDF file to storage'];
    }
    return ['ok' => true, 'bytes' => $bin];
}

/**
 * Decode pdf_base64 without writing (for GCS upload after Dompdf path).
 */
function offerLetterDecodePdfBase64(string $raw): ?string {
    $decoded = syncpediaDecodePdfBase64($raw);
    return (!empty($decoded['ok']) && isset($decoded['bytes'])) ? (string) $decoded['bytes'] : null;
}

$actionGet = $_GET['action'] ?? '';

// GET — stream stored PDF (same auth as list; JS uses fetch + Bearer token)
if ($method === 'GET' && $actionGet === 'pdf') {
    requireRole($tokenData, offerLettersMutatorRoles());
    offerLettersEnsurePdfPathColumn($db);
    $id = trim((string) ($_GET['id'] ?? ''));
    if ($id === '') {
        respond(['error' => 'id required'], 400);
    }
    $org = orgFilter($tokenData, 'ols');
    $params = array_merge([$id], $org['params']);
    $stmt = $db->prepare("SELECT ols.id, ols.pdf_path, ols.gcs_object FROM offer_letters_sent ols WHERE ols.id = ? AND {$org['where']} LIMIT 1");
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        respond(['error' => 'Not found'], 404);
    }
    $downloadName = 'offer-letter-' . preg_replace('/[^a-z0-9_-]/i', '_', $id) . '.pdf';
    $localPath = trim((string) ($row['pdf_path'] ?? ''));
    if ($localPath === '') {
        $localPath = syncpediaDocumentStorageRelativePath(offerLetterPdfFilePath($id));
    }
    // Also try absolute legacy path
    $absLegacy = offerLetterPdfFilePath($id);
    if (is_file($absLegacy)) {
        syncpediaDocumentStorageStreamPdf($absLegacy, $downloadName);
    }
    syncpediaDocumentStorageStreamLocalOrGcs(
        $localPath,
        isset($row['gcs_object']) ? (string) $row['gcs_object'] : null,
        $downloadName,
    );
}

// GET - List templates and sent letters
if ($method === 'GET') {
    $action = $_GET['action'] ?? 'templates';

    if ($action === 'templates') {
        requireRole($tokenData, offerLettersMutatorRoles());
        $org = offerLetterTemplateOrgFilter($tokenData, 't');
        // Do not select html_content: letterheads as data-URIs make the Offer Letters
        // page load multi‑MB JSON. Full HTML is fetched via action=template&id=.
        $stmt = $db->prepare("
            SELECT t.id, t.template_name, t.role_title, t.status, t.created_by, t.org_id,
                   t.created_at, t.updated_at, t.mail_json
            FROM offer_letter_templates t
            WHERE {$org['where']}
            ORDER BY t.created_at DESC
            LIMIT 500
        ");
        $stmt->execute($org['params']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$row) {
            $row['html_content'] = '';
        }
        unset($row);
        respond(['data' => $rows]);
    }

    if ($action === 'sent') {
        $org = orgFilter($tokenData, 'ols');
        try {
            // Do not select html_content: letterheads as data-URIs make 500 rows
            // exceed PHP memory / produce truncated JSON ("Invalid JSON response").
            $stmt = $db->prepare("
                SELECT ols.id, ols.template_id, ols.recipient_name, ols.recipient_email,
                       ols.role_title, ols.pdf_url, ols.status, ols.sent_by, ols.sent_at,
                       olt.template_name
                FROM offer_letters_sent ols
                LEFT JOIN offer_letter_templates olt ON ols.template_id = olt.id
                WHERE {$org['where']}
                ORDER BY ols.sent_at DESC
                LIMIT 500
            ");
            $stmt->execute($org['params']);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as &$row) {
                $row['html_content'] = '';
            }
            unset($row);
            respond(['data' => $rows]);
        } catch (Throwable $e) {
            error_log('offer_letters list sent: ' . $e->getMessage());
            respond(['error' => 'Could not load sent offer letters'], 500);
        }
    }

    if ($action === 'template' && !empty($_GET['id'])) {
        requireRole($tokenData, offerLettersMutatorRoles());
        $template = offerLettersFetchTemplateInScope($db, $tokenData, (string) $_GET['id']);
        if (!$template) {
            respond(['error' => 'Template not found'], 404);
        }
        respond(['data' => $template]);
    }

    respond(['error' => 'Invalid action'], 400);
}

// POST - Create template or send letter
if ($method === 'POST') {
    requireRole($tokenData, offerLettersMutatorRoles());
    $input = getInput();
    $action = $_GET['action'] ?? 'create_template';

    if ($action === 'create_template') {
        $id = generateUUID();
        $orgId = getOrgId($tokenData);
        if (($orgId === null || trim((string) $orgId) === '')
            && syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? '')) === 'super_admin') {
            $syncOrgStmt = $db->query("SELECT id FROM organizations WHERE LOWER(TRIM(slug)) = 'syncpedia' LIMIT 1");
            $orgId = $syncOrgStmt ? ($syncOrgStmt->fetchColumn() ?: null) : null;
        }
        $status = $input['status'] ?? 'active';
        $name = trim($input['template_name'] ?? '') ?: 'Untitled Template';
        $roleTitle = trim($input['role_title'] ?? '');
        $html = (string)($input['html_content'] ?? '');
        $mailJson = null;
        if (isset($input['mail_json'])) {
            $mailJson = is_string($input['mail_json'])
                ? $input['mail_json']
                : json_encode($input['mail_json'], JSON_UNESCAPED_UNICODE);
        }
        try {
            $stmt = $db->prepare("INSERT INTO offer_letter_templates (id, template_name, role_title, html_content, status, created_by, org_id, mail_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$id, $name, $roleTitle, $html, $status, $userId, $orgId, $mailJson]);
        } catch (Exception $e) {
            try {
                $stmt = $db->prepare("INSERT INTO offer_letter_templates (id, template_name, role_title, html_content, status, created_by, org_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$id, $name, $roleTitle, $html, $status, $userId, $orgId]);
                if ($mailJson !== null) {
                    try {
                        $db->prepare('UPDATE offer_letter_templates SET mail_json = ? WHERE id = ?')->execute([$mailJson, $id]);
                    } catch (Throwable $e3) { /* ignore */ }
                }
            } catch (Exception $e2) {
                try {
                    $stmt = $db->prepare("INSERT INTO offer_letter_templates (id, template_name, role_title, html_content, status, created_by) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$id, $name, $roleTitle, $html, $status, $userId]);
                } catch (Exception $e4) {
                    respond(['error' => 'Could not save template: ' . $e4->getMessage()], 500);
                }
            }
        }
        syncpediaAuditLog($db, $tokenData, 'created', 'offer_letter_template', (string) $id, 'Created offer letter template ' . $name);
        respond(['id' => $id, 'message' => 'Template created'], 201);
    }

    if ($action === 'send') {
        $id = generateUUID();
        $orgId = getOrgId($tokenData);
        if (($orgId === null || trim((string) $orgId) === '')
            && syncpediaNormalizeRoleKey((string) ($tokenData['role'] ?? '')) === 'super_admin') {
            $syncOrgStmt = $db->query("SELECT id FROM organizations WHERE LOWER(TRIM(slug)) = 'syncpedia' LIMIT 1");
            $orgId = $syncOrgStmt ? ($syncOrgStmt->fetchColumn() ?: null) : null;
        }
        $templateId = trim((string) ($input['template_id'] ?? ''));
        if ($templateId !== '') {
            $tpl = offerLettersFetchTemplateInScope($db, $tokenData, $templateId);
            if (!$tpl) {
                respond(['error' => 'Template not found in your organization'], 404);
            }
        }
        $html = (string)($input['html_content'] ?? '');
        // Keep the sent-row HTML small so list/insert cannot blow MySQL max_allowed_packet.
        // The issued PDF (GCS / local) is the document of record.
        $htmlForDb = $html;
        if (strlen($htmlForDb) > 180000) {
            $htmlForDb = '';
        }
        $recipientEmail = trim((string)($input['recipient_email'] ?? ''));
        if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            respond(['error' => 'Valid recipient email is required'], 400);
        }

        $pdfPath = offerLetterPdfFilePath($id);
        $pdfBytes = null;
        $gcsObject = null;
        $pdfBase64 = trim((string) ($input['pdf_base64'] ?? $input['pdfBase64'] ?? ''));
        if ($pdfBase64 !== '') {
            $persist = offerLetterPersistPdfBase64($pdfBase64, $pdfPath);
            if (empty($persist['ok'])) {
                respond(['error' => $persist['error'] ?? 'Could not save offer letter PDF'], 500);
            }
            $pdfBytes = isset($persist['bytes']) && is_string($persist['bytes']) ? $persist['bytes'] : @file_get_contents($pdfPath);
        } else {
            $rendered = offerLetterRenderHtmlToPdf($html, $pdfPath);
            if (empty($rendered['ok'])) {
                respond([
                    'error' => $rendered['error'] ?? 'Could not generate offer letter PDF',
                    'hint' => 'Upload php-backend/vendor (run install-vendor.sh) or retry — the app can send a browser-generated PDF.',
                ], 500);
            }
            $pdfBytes = is_file($pdfPath) ? @file_get_contents($pdfPath) : false;
        }
        if (!is_string($pdfBytes) || $pdfBytes === '') {
            respond(['error' => 'Could not read generated offer letter PDF'], 500);
        }

        $recipientName = trim((string)($input['recipient_name'] ?? 'Candidate'));
        if ($recipientName === '') {
            $recipientName = 'Candidate';
        }

        $gcsKey = function_exists('syncpediaGcsObjectKey')
            ? syncpediaGcsObjectKey(
                $orgId !== null && $orgId !== '' ? (string) $orgId : null,
                'offer-letters',
                $id,
                $recipientName
            )
            : '';
        if ($gcsKey !== '' && function_exists('syncpediaGcsEnabled') && syncpediaGcsEnabled()
            && function_exists('syncpediaGcsUploadObject')) {
            $up = syncpediaGcsUploadObject($gcsKey, $pdfBytes);
            if (!empty($up['ok']) && !empty($up['object'])) {
                $gcsObject = (string) $up['object'];
            } else {
                error_log('offer_letters GCS upload: ' . ($up['error'] ?? 'failed'));
            }
        }

        $pdfUrl = offerLetterPublicPdfUrl($id);
        $pdfPathRelative = syncpediaDocumentStorageRelativePath($pdfPath);

        $roleTitle = trim((string)($input['role_title'] ?? ''));
        $emailSubject = trim((string)($input['email_subject'] ?? ''));
        if ($emailSubject === '') {
            $emailSubject = 'Offer Letter' . ($roleTitle !== '' ? ' — ' . $roleTitle : '');
        }
        $emailHtml = trim((string)($input['email_html'] ?? ''));
        if ($emailHtml === '') {
            $emailHtml = '<p>Dear ' . htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8')
                . ',</p><p>Please find your offer letter attached as a PDF.</p>'
                . '<p>Regards,<br>Syncpedia HR</p>';
        }
        $safeName = preg_replace('/[^A-Za-z0-9_-]/', '_', $recipientName);
        $attachName = trim((string)($input['attachment_name'] ?? ''));
        if ($attachName === '') {
            $attachName = 'Offer_Letter_' . $safeName . '.pdf';
        }

        $cc = trim((string)($input['cc'] ?? ''));
        $bcc = trim((string)($input['bcc'] ?? ''));

        syncpediaSetMailContext($orgId !== '' ? $orgId : null, 'offer_letters');
        $mail = syncpediaSendHrHtmlEmail(
            $recipientEmail,
            $emailSubject,
            $emailHtml,
            [['path' => $pdfPath, 'name' => $attachName]],
            '',
            $cc,
            $bcc,
        );
        if (empty($mail['ok'])) {
            @unlink($pdfPath);
            respond(['error' => $mail['error'] ?? 'Could not send offer letter email'], 500);
        }

        // SMTP (especially Google) can take long enough for shared-hosting MySQL to
        // close the connection opened at request bootstrap. Reconnect only after
        // the mail operation so the sent-letter insert uses a live connection.
        try {
            $db = syncpediaCreatePdo();
        } catch (Throwable $e) {
            error_log('offer_letters reconnect after email: ' . $e->getMessage());
            respond([
                'id' => $id,
                'message' => 'Offer letter emailed, but the sent record could not be saved',
                'email_sent' => true,
                'record_saved' => false,
                'warning' => 'Database connection failed after email delivery. Do not resend; refresh Sent Letters later.',
                'from' => (string)($mail['from'] ?? syncpediaHrMailAddress()),
                'to' => $recipientEmail,
            ], 201);
        }

        try {
            $stmt = $db->prepare("INSERT INTO offer_letters_sent (id, template_id, recipient_name, recipient_email, role_title, html_content, pdf_url, status, sent_by, org_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $id,
                $input['template_id'] ?? null,
                $input['recipient_name'],
                $input['recipient_email'],
                $input['role_title'] ?? '',
                $htmlForDb,
                $pdfUrl,
                $input['status'] ?? 'sent',
                $userId,
                $orgId,
            ]);
        } catch (Throwable $e) {
            $isMissingOrgColumn = stripos($e->getMessage(), 'unknown column') !== false
                && stripos($e->getMessage(), 'org_id') !== false;
            if ($isMissingOrgColumn) {
                try {
                    $db = syncpediaCreatePdo();
                    $stmt = $db->prepare("INSERT INTO offer_letters_sent (id, template_id, recipient_name, recipient_email, role_title, html_content, pdf_url, status, sent_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $id,
                        $input['template_id'] ?? null,
                        $input['recipient_name'],
                        $input['recipient_email'],
                        $input['role_title'] ?? '',
                        $htmlForDb,
                        $pdfUrl,
                        $input['status'] ?? 'sent',
                        $userId,
                    ]);
                } catch (Throwable $fallbackError) {
                    error_log('offer_letters sent record fallback: ' . $fallbackError->getMessage());
                    respond([
                        'id' => $id,
                        'message' => 'Offer letter emailed, but the sent record could not be saved',
                        'email_sent' => true,
                        'record_saved' => false,
                        'warning' => 'The email was accepted by SMTP. Do not resend it.',
                        'from' => (string)($mail['from'] ?? syncpediaHrMailAddress()),
                        'to' => $recipientEmail,
                    ], 201);
                }
            } else {
                error_log('offer_letters sent record insert: ' . $e->getMessage());
                respond([
                    'id' => $id,
                    'message' => 'Offer letter emailed, but the sent record could not be saved',
                    'email_sent' => true,
                    'record_saved' => false,
                    'warning' => 'The email was accepted by SMTP. Do not resend it.',
                    'from' => (string)($mail['from'] ?? syncpediaHrMailAddress()),
                    'to' => $recipientEmail,
                ], 201);
            }
        }
        try {
            $db->prepare('UPDATE offer_letters_sent SET pdf_path = ?, gcs_object = ? WHERE id = ?')->execute([
                $pdfPathRelative,
                $gcsObject,
                $id,
            ]);
        } catch (Throwable $e) {
            try {
                $db->prepare('UPDATE offer_letters_sent SET pdf_path = ? WHERE id = ?')->execute([$pdfPathRelative, $id]);
            } catch (Throwable $e2) {
                error_log('offer_letters pdf_path update: ' . $e2->getMessage());
            }
            error_log('offer_letters gcs_object update: ' . $e->getMessage());
        }

        // Free Hostinger disk once GCS has the durable copy
        if ($gcsObject !== null && $gcsObject !== '') {
            syncpediaDocumentStorageDeleteLocal($pdfPathRelative);
            if (is_file($pdfPath)) {
                @unlink($pdfPath);
            }
        }

        syncpediaAuditLog($db, $tokenData, 'sent', 'offer_letter', (string) $id, 'Sent offer letter to ' . $recipientName . ($recipientEmail ? ' (' . $recipientEmail . ')' : '') . ($roleTitle !== '' ? ' for ' . $roleTitle : ''));
        respond([
            'id' => $id,
            'message' => 'Offer letter sent',
            'pdf_url' => $pdfUrl,
            'pdf_path' => $pdfPathRelative,
            'email_sent' => true,
            'from' => (string)($mail['from'] ?? syncpediaHrMailAddress()),
            'to' => $recipientEmail,
        ], 201);
    }

    if ($action === 'bulk_send') {
        respond([
            'error' => 'bulk_send is retired. Use action=send for each letter so email is actually delivered.',
        ], 410);
    }

    respond(['error' => 'Invalid action'], 400);
}

// PUT - Update template
if ($method === 'PUT') {
    requireRole($tokenData, offerLettersMutatorRoles());
    $id = $_GET['id'] ?? '';
    if (!$id) respond(['error' => 'ID required'], 400);

    if (!offerLettersFetchTemplateInScope($db, $tokenData, $id)) {
        respond(['error' => 'Template not found'], 404);
    }

    $input = getInput();
    $fields = [];
    $params = [];

    foreach (['template_name', 'role_title', 'html_content', 'status'] as $f) {
        if (array_key_exists($f, $input)) {
            $fields[] = "$f = ?";
            $params[] = $input[$f];
        }
    }
    if (array_key_exists('mail_json', $input)) {
        $fields[] = 'mail_json = ?';
        $params[] = is_string($input['mail_json'])
            ? $input['mail_json']
            : json_encode($input['mail_json'], JSON_UNESCAPED_UNICODE);
    }
    if (empty($fields)) respond(['error' => 'Nothing to update'], 400);

    $params[] = $id;
    $auditLabel = syncpediaAuditLabel($db, 'offer_letter_templates', (string) $id, ['template_name']);
    $stmt = $db->prepare("UPDATE offer_letter_templates SET " . implode(', ', $fields) . " WHERE id = ?");
    $stmt->execute($params);
    syncpediaAuditLog($db, $tokenData, 'updated', 'offer_letter_template', (string) $id, 'Updated offer letter template ' . $auditLabel);
    respond(['message' => 'Template updated']);
}

// DELETE - Delete template or sent letter
if ($method === 'DELETE') {
    requireRole($tokenData, ['admin', 'super_admin', 'org']);
    $id = $_GET['id'] ?? '';
    if (!$id) respond(['error' => 'ID required'], 400);

    $action = $_GET['action'] ?? 'template';

    if ($action === 'sent') {
        $auditLabel = syncpediaAuditLabel($db, 'offer_letters_sent', (string) $id, ['recipient_name', 'recipient_email', 'role_title']);
        if (!offerLettersPurgeSentRecord($db, $tokenData, $id)) {
            respond(['error' => 'Sent letter not found'], 404);
        }
        syncpediaAuditLog($db, $tokenData, 'deleted', 'offer_letter', (string) $id, 'Deleted sent offer letter ' . $auditLabel);
        respond(['message' => 'Deleted successfully']);
    } else {
        if (!offerLettersFetchTemplateInScope($db, $tokenData, $id)) {
            respond(['error' => 'Template not found'], 404);
        }
        $auditTplLabel = syncpediaAuditLabel($db, 'offer_letter_templates', (string) $id, ['template_name']);
        $stmt = $db->prepare("DELETE FROM offer_letter_templates WHERE id = ?");
        $stmt->execute([$id]);
        syncpediaAuditLog($db, $tokenData, 'deleted', 'offer_letter_template', (string) $id, 'Deleted offer letter template ' . $auditTplLabel);
    }
    respond(['message' => 'Deleted successfully']);
}

respond(['error' => 'Method not allowed'], 405);

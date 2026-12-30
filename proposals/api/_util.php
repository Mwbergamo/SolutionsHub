<?php
declare(strict_types=1);

/**
 * proposals/api/_util.php -- shared helpers for every proposals/api/*.php
 * endpoint. Same shape as marketing/api/_util.php: identity comes straight
 * from the shared Microsoft 365 session, every signed-in rep can use the app.
 */

require_once __DIR__ . '/db.php';

function proposals_respond(int $httpCode, array $payload): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code($httpCode);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function proposals_read_json_body(int $maxBytes = 8388608): array
{
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes);
    $data = json_decode((string) $raw, true);
    return is_array($data) ? $data : [];
}

/** Signed-in user's { name, email }, or 401. Releases the session lock right away. */
function proposals_require_login(): array
{
    require_once __DIR__ . '/../../auth/session.php';
    $user = auth_current_user();
    if (session_status() === PHP_SESSION_ACTIVE) {
        // Generation runs for a minute or more in the background; never hold
        // the shared session lock that long or every other tab would stall.
        session_write_close();
    }
    if ($user === null) {
        proposals_respond(401, ['ok' => false, 'error' => 'Not signed in.']);
    }
    return ['name' => (string) ($user['name'] ?? ''), 'email' => (string) ($user['email'] ?? '')];
}

/** One non-deleted proposal row, or 404. */
function proposals_require(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM proposals WHERE id = :id AND deleted_at IS NULL');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        proposals_respond(404, ['ok' => false, 'error' => 'Proposal not found.']);
    }
    return $row;
}

function proposals_types(): array
{
    return ['custom' => 'Custom Solution', 'peoplefirst' => 'PeopleFirst Solution'];
}

/** The rep-facing formatting / export choices, with defaults. */
function proposals_default_prefs(): array
{
    return [
        'tone' => 'consultative',          // executive | consultative | technical
        'length' => 'standard',            // brief | standard | detailed
        'pricing' => 'itemized',           // itemized | subtotals | totals | none
        'show_part_numbers' => true,
        'show_images' => true,
        'sections' => [
            'executive_summary' => true,
            'situation' => true,
            'solution_overview' => true,
            'outcomes' => true,
            'program' => true,
            'products' => true,
            'investment' => true,
            'timeline' => true,
            'why_codeblue' => true,
            'next_steps' => true,
            'assumptions' => false,
            'acceptance' => true,
        ],
        'export_format' => 'pdf',          // pdf | docx | html
        'page_size' => 'letter',           // letter | a4
        'cover' => 'bands',                // bands | classic (proposals/brand.js covers)
        'valid_days' => 30,
        'proposal_date' => '',
    ];
}

/** Merges stored prefs over the defaults, keeping only known keys / values. */
function proposals_clean_prefs($in): array
{
    $d = proposals_default_prefs();
    if (!is_array($in)) {
        return $d;
    }
    $enum = [
        'tone' => ['executive', 'consultative', 'technical'],
        'length' => ['brief', 'standard', 'detailed'],
        'pricing' => ['itemized', 'subtotals', 'totals', 'none'],
        'export_format' => ['pdf', 'docx', 'html'],
        'page_size' => ['letter', 'a4'],
        'cover' => ['bands', 'classic'],
    ];
    foreach ($enum as $k => $allowed) {
        if (isset($in[$k]) && in_array($in[$k], $allowed, true)) {
            $d[$k] = $in[$k];
        }
    }
    foreach (['show_part_numbers', 'show_images'] as $k) {
        if (array_key_exists($k, $in)) {
            $d[$k] = (bool) $in[$k];
        }
    }
    if (isset($in['sections']) && is_array($in['sections'])) {
        foreach ($d['sections'] as $k => $v) {
            if (array_key_exists($k, $in['sections'])) {
                $d['sections'][$k] = (bool) $in['sections'][$k];
            }
        }
    }
    if (isset($in['valid_days'])) {
        $d['valid_days'] = max(0, min(365, (int) $in['valid_days']));
    }
    if (isset($in['proposal_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $in['proposal_date'])) {
        $d['proposal_date'] = (string) $in['proposal_date'];
    }
    return $d;
}

function proposals_row(array $r, bool $full = false): array
{
    $out = [
        'id' => (int) $r['id'],
        'title' => $r['title'],
        'type' => $r['type'],
        'type_label' => proposals_types()[$r['type']] ?? 'Custom Solution',
        'customer_name' => $r['customer_name'],
        'contact_name' => $r['contact_name'],
        'contact_title' => $r['contact_title'],
        'sell_quote_number' => $r['sell_quote_number'],
        'status' => $r['status'],
        'job_error' => $r['job_error'],
        'job_started_at' => $r['job_started_at'],
        'generated_at' => $r['generated_at'],
        'version' => (int) $r['version'],
        'created_at' => $r['created_at'],
        'created_by_name' => $r['created_by_name'],
        'created_by_email' => $r['created_by_email'],
        'updated_at' => $r['updated_at'],
        'updated_by_name' => $r['updated_by_name'],
    ];
    if ($full) {
        $out['rep_prompt'] = $r['rep_prompt'];
        $out['prefs'] = proposals_clean_prefs(json_decode((string) $r['prefs_json'], true));
        $out['content'] = $r['content_json'] !== null ? json_decode((string) $r['content_json'], true) : null;
    }
    return $out;
}

function proposals_source_row(array $r): array
{
    $text = (string) $r['extracted_text'];
    return [
        'id' => (int) $r['id'],
        'kind' => $r['kind'],
        'label' => $r['label'],
        'url' => $r['url'],
        'original_filename' => $r['original_filename'],
        'ext' => $r['ext'],
        'size_bytes' => (int) $r['size_bytes'],
        'text_chars' => mb_strlen($text),
        'preview' => mb_substr(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, 220),
        'send_as_document' => (bool) $r['send_as_document'],
        'note' => $r['note'],
        'created_at' => $r['created_at'],
        'created_by_name' => $r['created_by_name'],
    ];
}

function proposals_image_row(array $r): array
{
    return [
        'id' => (int) $r['id'],
        'source_id' => $r['source_id'] !== null ? (int) $r['source_id'] : null,
        'origin' => $r['origin'],
        'caption' => $r['caption'],
        'width' => (int) $r['width'],
        'height' => (int) $r['height'],
        'source_url' => $r['source_url'],
        'url' => 'api/images.php?id=' . (int) $r['id'],
    ];
}

function proposals_touch(PDO $pdo, int $id, array $user): void
{
    $stmt = $pdo->prepare('UPDATE proposals SET updated_at = :t, updated_by_name = :n WHERE id = :id');
    $stmt->execute([':t' => proposals_now(), ':n' => $user['name'], ':id' => $id]);
}

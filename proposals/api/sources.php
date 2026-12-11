<?php
declare(strict_types=1);

/**
 * proposals/api/sources.php -- the context a rep gives a proposal.
 *
 * GET  ?action=list&proposal_id=N            -> { ok, sources:[...], images:[...] }
 * POST ?action=upload   multipart: proposal_id, file
 *                                            -> { ok, source?, images_added, note }
 * POST ?action=paste    { proposal_id, label, text }
 * POST ?action=link     { proposal_id, url }
 * POST ?action=note     { source_id, note }  -- rep's note on how to use it
 * POST ?action=delete   { source_id }         -- also removes its pictures
 * POST ?action=image_caption { image_id, caption }
 * POST ?action=image_delete  { image_id }
 *
 * Text extraction happens here, once (see sources-core.php).
 */

require_once __DIR__ . '/sources-core.php';

$pdo = proposals_db();
$user = proposals_require_login();
$action = $_GET['action'] ?? '';

function proposals_sources_payload(PDO $pdo, int $proposalId): array
{
    $s = $pdo->prepare('SELECT * FROM sources WHERE proposal_id = :p ORDER BY id');
    $s->execute([':p' => $proposalId]);
    $i = $pdo->prepare('SELECT * FROM images WHERE proposal_id = :p ORDER BY id');
    $i->execute([':p' => $proposalId]);
    return [
        'sources' => array_map('proposals_source_row', $s->fetchAll(PDO::FETCH_ASSOC)),
        'images' => array_map('proposals_image_row', $i->fetchAll(PDO::FETCH_ASSOC)),
    ];
}

function proposals_check_source_room(PDO $pdo, int $proposalId): void
{
    $n = (int) $pdo->query('SELECT COUNT(*) FROM sources WHERE proposal_id = ' . $proposalId)->fetchColumn();
    if ($n >= PROPOSALS_MAX_SOURCES) {
        proposals_respond(400, ['ok' => false, 'error' => 'This proposal already has ' . PROPOSALS_MAX_SOURCES . ' sources. Remove one to add another.']);
    }
}

function proposals_insert_source(PDO $pdo, int $proposalId, array $user, array $f): int
{
    $stmt = $pdo->prepare('INSERT INTO sources (proposal_id, kind, label, url, original_filename, ext, size_bytes, extracted_text, send_as_document, note, created_at, created_by_name)
        VALUES (:p, :k, :l, :u, :fn, :e, :sz, :t, :d, :n, :at, :by)');
    $stmt->execute([
        ':p' => $proposalId,
        ':k' => $f['kind'],
        ':l' => mb_substr((string) ($f['label'] ?? ''), 0, 200),
        ':u' => mb_substr((string) ($f['url'] ?? ''), 0, 2000),
        ':fn' => (string) ($f['original_filename'] ?? ''),
        ':e' => (string) ($f['ext'] ?? ''),
        ':sz' => (int) ($f['size_bytes'] ?? 0),
        ':t' => (string) ($f['text'] ?? ''),
        ':d' => !empty($f['send_as_document']) ? 1 : 0,
        ':n' => (string) ($f['note'] ?? ''),
        ':at' => proposals_now(),
        ':by' => $user['name'],
    ]);
    return (int) $pdo->lastInsertId();
}

/** Stores a PDF's bytes under data/sources/<id>/source.pdf. */
function proposals_place_pdf(int $sourceId, string $bytesOrPath, bool $isPath, bool $isUpload): void
{
    $dir = proposals_source_dir($sourceId);
    if (!is_dir($dir)) {
        mkdir($dir, 0770, true);
    }
    $dest = $dir . '/source.pdf';
    $ok = $isPath
        ? ($isUpload ? move_uploaded_file($bytesOrPath, $dest) : rename($bytesOrPath, $dest))
        : file_put_contents($dest, $bytesOrPath) !== false;
    if (!$ok) {
        proposals_respond(500, ['ok' => false, 'error' => 'Could not save the PDF.']);
    }
}

if ($action === 'list') {
    $proposalId = (int) ($_GET['proposal_id'] ?? 0);
    proposals_require($pdo, $proposalId);
    proposals_respond(200, ['ok' => true] + proposals_sources_payload($pdo, $proposalId));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    proposals_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

if ($action === 'upload') {
    @set_time_limit(120);
    $proposalId = (int) ($_POST['proposal_id'] ?? 0);
    proposals_require($pdo, $proposalId);

    if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
        proposals_respond(400, ['ok' => false, 'error' => 'No file was received.']);
    }
    $err = (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        proposals_respond(400, ['ok' => false, 'error' => 'That file is larger than the server accepts.']);
    }
    if ($err !== UPLOAD_ERR_OK) {
        proposals_respond(400, ['ok' => false, 'error' => 'The upload failed. Try again.']);
    }
    $name = basename((string) $_FILES['file']['name']);
    $tmp = (string) $_FILES['file']['tmp_name'];
    $size = (int) $_FILES['file']['size'];
    $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

    if (in_array($ext, ['doc', 'xls', 'ppt'], true)) {
        proposals_respond(400, ['ok' => false, 'error' => "Older .$ext files can't be read. Open it and Save As ." . $ext . "x, then upload that."]);
    }
    if (!in_array($ext, proposals_accepted_extensions(), true)) {
        proposals_respond(400, ['ok' => false, 'error' => 'That file type isn\'t accepted. Use PDF, Word (.docx), Excel (.xlsx), PowerPoint (.pptx), CSV, text, or a picture.']);
    }
    if ($size <= 0) {
        proposals_respond(400, ['ok' => false, 'error' => 'That file is empty.']);
    }
    if ($size > PROPOSALS_MAX_UPLOAD_BYTES) {
        proposals_respond(400, ['ok' => false, 'error' => 'That file is larger than the 25 MB limit.']);
    }
    $head = (string) @file_get_contents($tmp, false, null, 0, 5);

    // Pictures go straight to the product pictures, no source row.
    if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
        $caption = trim(preg_replace('/[_\-]+/', ' ', (string) pathinfo($name, PATHINFO_FILENAME)) ?? '');
        $imgId = proposals_store_image($pdo, $proposalId, null, 'upload', (string) file_get_contents($tmp), $caption, '', 60, 8.0);
        if ($imgId === null) {
            proposals_respond(400, ['ok' => false, 'error' => 'That picture couldn\'t be used (it may be too small, an unusual shape, a duplicate, or the proposal already has ' . PROPOSALS_MAX_IMAGES . ' pictures).']);
        }
        proposals_touch($pdo, $proposalId, $user);
        proposals_respond(200, ['ok' => true, 'images_added' => 1] + proposals_sources_payload($pdo, $proposalId));
    }

    proposals_check_source_room($pdo, $proposalId);

    if ($ext === 'pdf') {
        if (substr($head, 0, 4) !== '%PDF') {
            proposals_respond(400, ['ok' => false, 'error' => 'That file doesn\'t look like a valid PDF.']);
        }
        if ($size > PROPOSALS_MAX_PDF_BYTES) {
            proposals_respond(400, ['ok' => false, 'error' => 'PDFs can be up to 20 MB.']);
        }
        $pdo->beginTransaction();
        $sid = proposals_insert_source($pdo, $proposalId, $user, [
            'kind' => 'file', 'label' => $name, 'original_filename' => $name, 'ext' => 'pdf', 'size_bytes' => $size,
            'text' => '', 'send_as_document' => true,
        ]);
        $pdo->commit();
        proposals_place_pdf($sid, $tmp, true, true);
        proposals_touch($pdo, $proposalId, $user);
        proposals_respond(200, ['ok' => true, 'images_added' => 0] + proposals_sources_payload($pdo, $proposalId));
    }

    if (in_array($ext, ['docx', 'xlsx', 'xlsm', 'pptx'], true) && substr($head, 0, 2) !== 'PK') {
        proposals_respond(400, ['ok' => false, 'error' => "That file doesn't look like a valid .$ext file."]);
    }

    try {
        $result = match ($ext) {
            'docx' => proposals_extract_docx($tmp),
            'xlsx', 'xlsm' => proposals_extract_xlsx($tmp),
            'pptx' => proposals_extract_pptx($tmp),
            default => ['text' => (string) file_get_contents($tmp), 'images' => []],
        };
    } catch (ProposalsSourceError $e) {
        proposals_respond(400, ['ok' => false, 'error' => $e->getMessage()]);
    }
    $text = proposals_cap_text($result['text'], $ext === 'xlsx' || $ext === 'xlsm' || $ext === 'csv' ? PROPOSALS_MAX_TEXT_CHARS * 2 : PROPOSALS_MAX_TEXT_CHARS);
    if ($text === '' && $result['images'] === []) {
        proposals_respond(400, ['ok' => false, 'error' => 'No text or pictures could be read from that file.']);
    }

    $sid = proposals_insert_source($pdo, $proposalId, $user, [
        'kind' => 'file', 'label' => $name, 'original_filename' => $name, 'ext' => $ext, 'size_bytes' => $size, 'text' => $text,
    ]);
    $added = 0;
    foreach ($result['images'] as $img) {
        $cap = 'From ' . $name;
        if (proposals_store_image($pdo, $proposalId, $sid, 'document', $img['bytes'], $cap, '', 150, 6.5) !== null) {
            $added++;
        }
    }
    proposals_touch($pdo, $proposalId, $user);
    proposals_respond(200, ['ok' => true, 'images_added' => $added] + proposals_sources_payload($pdo, $proposalId));
}

if ($action === 'paste') {
    $b = proposals_read_json_body();
    $proposalId = (int) ($b['proposal_id'] ?? 0);
    proposals_require($pdo, $proposalId);
    proposals_check_source_room($pdo, $proposalId);
    $text = proposals_cap_text((string) ($b['text'] ?? ''));
    if ($text === '') {
        proposals_respond(400, ['ok' => false, 'error' => 'Paste some text first.']);
    }
    $label = trim((string) ($b['label'] ?? '')) ?: ('Pasted notes ' . date('M j, g:ia'));
    proposals_insert_source($pdo, $proposalId, $user, ['kind' => 'paste', 'label' => $label, 'text' => $text, 'size_bytes' => strlen($text)]);
    proposals_touch($pdo, $proposalId, $user);
    proposals_respond(200, ['ok' => true] + proposals_sources_payload($pdo, $proposalId));
}

if ($action === 'link') {
    @set_time_limit(120);
    $b = proposals_read_json_body();
    $proposalId = (int) ($b['proposal_id'] ?? 0);
    proposals_require($pdo, $proposalId);
    proposals_check_source_room($pdo, $proposalId);
    $url = trim((string) ($b['url'] ?? ''));
    if ($url !== '' && !preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        proposals_respond(400, ['ok' => false, 'error' => 'That doesn\'t look like a web address.']);
    }

    try {
        $r = proposals_http_get($url);
    } catch (ProposalsSourceError $e) {
        proposals_respond(400, ['ok' => false, 'error' => $e->getMessage()]);
    }
    if ($r['status'] === 403 || $r['status'] === 401) {
        proposals_respond(400, ['ok' => false, 'error' => 'That site blocked the request (HTTP ' . $r['status'] . '). Save the page as a PDF and upload it, or paste the text instead.']);
    }
    if ($r['status'] < 200 || $r['status'] >= 300) {
        proposals_respond(400, ['ok' => false, 'error' => 'That link returned HTTP ' . $r['status'] . '.']);
    }
    $host = (string) parse_url($r['url'], PHP_URL_HOST);

    if (str_contains($r['type'], 'application/pdf') || str_starts_with($r['body'], '%PDF')) {
        if (strlen($r['body']) > PROPOSALS_MAX_PDF_BYTES) {
            proposals_respond(400, ['ok' => false, 'error' => 'That PDF is larger than 20 MB.']);
        }
        $fname = basename((string) parse_url($r['url'], PHP_URL_PATH)) ?: 'linked.pdf';
        $sid = proposals_insert_source($pdo, $proposalId, $user, [
            'kind' => 'link', 'label' => $fname . ' (' . $host . ')', 'url' => $r['url'], 'original_filename' => $fname,
            'ext' => 'pdf', 'size_bytes' => strlen($r['body']), 'send_as_document' => true,
        ]);
        proposals_place_pdf($sid, $r['body'], false, false);
        proposals_touch($pdo, $proposalId, $user);
        proposals_respond(200, ['ok' => true, 'images_added' => 0] + proposals_sources_payload($pdo, $proposalId));
    }

    if (str_starts_with($r['type'], 'image/')) {
        $id = proposals_store_image($pdo, $proposalId, null, 'link', $r['body'], basename((string) parse_url($r['url'], PHP_URL_PATH)), $r['url'], 60, 8.0);
        if ($id === null) {
            proposals_respond(400, ['ok' => false, 'error' => 'That picture couldn\'t be used (too small, a duplicate, or an unusual shape).']);
        }
        proposals_touch($pdo, $proposalId, $user);
        proposals_respond(200, ['ok' => true, 'images_added' => 1] + proposals_sources_payload($pdo, $proposalId));
    }

    if (!str_contains($r['type'], 'html') && !str_contains($r['type'], 'xml') && $r['type'] !== '') {
        $text = proposals_cap_text(str_contains($r['type'], 'text/') ? $r['body'] : '');
        if ($text === '') {
            proposals_respond(400, ['ok' => false, 'error' => 'That link isn\'t a web page, PDF or picture that can be read.']);
        }
        proposals_insert_source($pdo, $proposalId, $user, ['kind' => 'link', 'label' => $host, 'url' => $r['url'], 'text' => $text, 'size_bytes' => strlen($text)]);
        proposals_touch($pdo, $proposalId, $user);
        proposals_respond(200, ['ok' => true, 'images_added' => 0] + proposals_sources_payload($pdo, $proposalId));
    }

    $page = proposals_parse_html($r['body'], $r['url']);
    $text = proposals_cap_text($page['text'], 30000);
    $label = ($page['title'] !== '' ? mb_substr($page['title'], 0, 120) : $host);
    $note = '';
    if (mb_strlen(trim($page['text'])) < 400) {
        $note = 'Very little text came back from this page (it may load its content with JavaScript). If the proposal misses details, save the page as a PDF and upload it.';
    }
    $sid = proposals_insert_source($pdo, $proposalId, $user, [
        'kind' => 'link', 'label' => $label, 'url' => $r['url'], 'text' => $text, 'size_bytes' => strlen($r['body']), 'note' => $note,
    ]);
    $added = proposals_download_images($pdo, $proposalId, $sid, $page['images'], PROPOSALS_LINK_IMAGES);
    proposals_touch($pdo, $proposalId, $user);
    proposals_respond(200, ['ok' => true, 'images_added' => $added, 'warning' => $note] + proposals_sources_payload($pdo, $proposalId));
}

if ($action === 'note') {
    $b = proposals_read_json_body();
    $sid = (int) ($b['source_id'] ?? 0);
    $row = $pdo->query('SELECT proposal_id FROM sources WHERE id = ' . $sid)->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        proposals_respond(404, ['ok' => false, 'error' => 'Source not found.']);
    }
    $stmt = $pdo->prepare('UPDATE sources SET note = :n WHERE id = :id');
    $stmt->execute([':n' => mb_substr(trim((string) ($b['note'] ?? '')), 0, 1000), ':id' => $sid]);
    proposals_respond(200, ['ok' => true] + proposals_sources_payload($pdo, (int) $row['proposal_id']));
}

if ($action === 'delete') {
    $b = proposals_read_json_body();
    $sid = (int) ($b['source_id'] ?? 0);
    $row = $pdo->query('SELECT proposal_id FROM sources WHERE id = ' . $sid)->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        proposals_respond(404, ['ok' => false, 'error' => 'Source not found.']);
    }
    foreach ($pdo->query('SELECT id, ext FROM images WHERE source_id = ' . $sid)->fetchAll(PDO::FETCH_ASSOC) as $im) {
        @unlink(proposals_image_path((int) $im['id'], $im['ext']));
    }
    $pdo->exec('DELETE FROM images WHERE source_id = ' . $sid);
    $pdo->exec('DELETE FROM sources WHERE id = ' . $sid);
    $dir = proposals_source_dir($sid);
    if (is_dir($dir)) {
        foreach ((array) glob($dir . '/*') as $f) {
            @unlink((string) $f);
        }
        @rmdir($dir);
    }
    proposals_touch($pdo, (int) $row['proposal_id'], $user);
    proposals_respond(200, ['ok' => true] + proposals_sources_payload($pdo, (int) $row['proposal_id']));
}

if ($action === 'image_caption' || $action === 'image_delete') {
    $b = proposals_read_json_body();
    $iid = (int) ($b['image_id'] ?? 0);
    $im = $pdo->query('SELECT * FROM images WHERE id = ' . $iid)->fetch(PDO::FETCH_ASSOC);
    if ($im === false) {
        proposals_respond(404, ['ok' => false, 'error' => 'Picture not found.']);
    }
    if ($action === 'image_caption') {
        $stmt = $pdo->prepare('UPDATE images SET caption = :c WHERE id = :id');
        $stmt->execute([':c' => mb_substr(trim((string) ($b['caption'] ?? '')), 0, 200), ':id' => $iid]);
    } else {
        @unlink(proposals_image_path($iid, $im['ext']));
        $pdo->exec('DELETE FROM images WHERE id = ' . $iid);
    }
    proposals_respond(200, ['ok' => true] + proposals_sources_payload($pdo, (int) $im['proposal_id']));
}

proposals_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

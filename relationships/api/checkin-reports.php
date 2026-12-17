<?php
/**
 * relationships/api/checkin-reports.php
 *
 * Customer Check-in Report Writer -- added 2026-12-17 per Michael. Saves the
 * editor's working copy of each check-in report (which elements are on it, in
 * what order, edited titles, talking points, hidden rows, chosen marketing
 * pieces) so a rep can come back to a report. The DATA in each element
 * (contacts, computers, licenses, network, risk scans) is NOT stored here --
 * the editor reads it live from the existing endpoints every time.
 *
 * The finished report itself is filed through documents.php?action=upload
 * (category "Check-in Report"), which keeps a copy in Customer Documents and
 * attaches it to the customer's ConnectWise company. 'mark_final' then records
 * which document that was on the draft.
 *
 * GET  ?action=list&customer_id=N -> { ok, reports: [ {id, title, updated_at, updated_by_name, final_*} ] }
 * GET  ?action=get&id=N           -> { ok, report: {..., state} }
 * POST ?action=save               { id?, customer_id, title, state } -> { ok, report }
 * POST ?action=delete             { id } -> { ok }   (soft delete)
 * POST ?action=mark_final         { id, document_id, format } -> { ok, report }
 * POST ?action=upload_image       multipart: customer_id, file -> { ok, image: {id, url, width, height} }
 * GET  ?action=image&id=N         streams a picture used in a Text / Notes section
 *
 * Pictures (added 2026-12-17) live on disk under data/checkin-images/<customer_id>/ -- data/.htaccess
 * blocks direct access, so they are only ever served by the 'image' action after the login and
 * territory checks. PNG, JPEG, GIF and WebP up to 15 MB; the editor shrinks large photos first.
 *
 * Same login + territory rules as Customer Documents.
 */

declare(strict_types=1);

require_once __DIR__ . '/_util.php';
require_once __DIR__ . '/territory-access.php';

$pdo = relationships_db();
$user = relationships_require_login($pdo);
$allowedTerritories = relationships_allowed_territories($pdo);

$pdo->exec('CREATE TABLE IF NOT EXISTS checkin_reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    customer_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    state TEXT NOT NULL,
    created_by_user_id INTEGER,
    created_by_name TEXT NOT NULL DEFAULT \'\',
    created_at TEXT NOT NULL DEFAULT (datetime(\'now\')),
    updated_by_name TEXT NOT NULL DEFAULT \'\',
    updated_at TEXT NOT NULL DEFAULT (datetime(\'now\')),
    final_document_id INTEGER,
    final_format TEXT,
    final_saved_at TEXT,
    final_saved_by_name TEXT,
    deleted_at TEXT
)');
$pdo->exec('CREATE INDEX IF NOT EXISTS idx_checkin_reports_customer ON checkin_reports(customer_id, deleted_at)');
$pdo->exec('CREATE TABLE IF NOT EXISTS checkin_report_images (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    customer_id INTEGER NOT NULL,
    stored_filename TEXT NOT NULL,
    mime TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    width INTEGER,
    height INTEGER,
    original_filename TEXT NOT NULL DEFAULT \'\',
    uploaded_by_name TEXT NOT NULL DEFAULT \'\',
    uploaded_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
)');

function checkin_report_image_dir(int $customerId): string
{
    return __DIR__ . '/../data/checkin-images/' . $customerId;
}

function checkin_report_require_customer(PDO $pdo, ?array $allowedTerritories, int $customerId): array
{
    $stmt = $pdo->prepare('SELECT id, name, territory_name FROM customers WHERE id = :id');
    $stmt->execute([':id' => $customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($customer === false) {
        relationships_respond(404, ['ok' => false, 'error' => 'Customer not found.']);
    }
    relationships_require_territory_scope($allowedTerritories, $customer['territory_name']);
    return $customer;
}

function checkin_report_load(PDO $pdo, ?array $allowedTerritories, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM checkin_reports WHERE id = :id AND deleted_at IS NULL');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        relationships_respond(404, ['ok' => false, 'error' => 'That report was not found. It may have been deleted.']);
    }
    checkin_report_require_customer($pdo, $allowedTerritories, (int) $row['customer_id']);
    return $row;
}

function checkin_report_row(array $r, bool $withState): array
{
    $out = [
        'id' => (int) $r['id'],
        'customer_id' => (int) $r['customer_id'],
        'title' => (string) $r['title'],
        'created_by_name' => (string) $r['created_by_name'],
        'created_at' => (string) $r['created_at'],
        'updated_by_name' => (string) $r['updated_by_name'],
        'updated_at' => (string) $r['updated_at'],
        'final_document_id' => $r['final_document_id'] !== null ? (int) $r['final_document_id'] : null,
        'final_format' => $r['final_format'],
        'final_saved_at' => $r['final_saved_at'],
        'final_saved_by_name' => $r['final_saved_by_name'],
    ];
    if ($withState) {
        $state = json_decode((string) $r['state'], true);
        $out['state'] = is_array($state) ? $state : ['blocks' => []];
    }
    return $out;
}

$action = $_GET['action'] ?? '';

if ($action === 'list') {
    $customerId = (int) ($_GET['customer_id'] ?? 0);
    if ($customerId <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing customer_id.']);
    }
    checkin_report_require_customer($pdo, $allowedTerritories, $customerId);
    $stmt = $pdo->prepare('SELECT * FROM checkin_reports WHERE customer_id = :c AND deleted_at IS NULL ORDER BY updated_at DESC, id DESC');
    $stmt->execute([':c' => $customerId]);
    $reports = array_map(static fn (array $r): array => checkin_report_row($r, false), $stmt->fetchAll(PDO::FETCH_ASSOC));
    relationships_respond(200, ['ok' => true, 'reports' => $reports]);
}

if ($action === 'get') {
    $row = checkin_report_load($pdo, $allowedTerritories, (int) ($_GET['id'] ?? 0));
    relationships_respond(200, ['ok' => true, 'report' => checkin_report_row($row, true)]);
}

if ($action === 'image') {
    $stmt = $pdo->prepare('SELECT * FROM checkin_report_images WHERE id = :id');
    $stmt->execute([':id' => (int) ($_GET['id'] ?? 0)]);
    $img = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($img === false) {
        relationships_respond(404, ['ok' => false, 'error' => 'Picture not found.']);
    }
    checkin_report_require_customer($pdo, $allowedTerritories, (int) $img['customer_id']);
    $path = checkin_report_image_dir((int) $img['customer_id']) . '/' . basename((string) $img['stored_filename']);
    if (!is_file($path)) {
        relationships_respond(404, ['ok' => false, 'error' => 'That picture is no longer on the server.']);
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $img['mime']);
    header('Content-Length: ' . (string) filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    readfile($path);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    relationships_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

if ($action === 'upload_image') {
    $customerId = (int) ($_POST['customer_id'] ?? 0);
    if ($customerId <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing customer_id.']);
    }
    checkin_report_require_customer($pdo, $allowedTerritories, $customerId);
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || (int) $file['error'] !== UPLOAD_ERR_OK) {
        $code = is_array($file) ? (int) $file['error'] : -1;
        relationships_respond(400, ['ok' => false, 'error' => ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) ? 'That picture is too large.' : 'The picture did not upload. Please try again.']);
    }
    $size = (int) $file['size'];
    if ($size <= 0 || $size > 15 * 1024 * 1024) {
        relationships_respond(400, ['ok' => false, 'error' => 'Pictures can be up to 15 MB.']);
    }
    // Trust the file's own contents, not its name or the browser's type.
    $info = @getimagesize($file['tmp_name']);
    $types = [IMAGETYPE_PNG => ['png', 'image/png'], IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_GIF => ['gif', 'image/gif'], IMAGETYPE_WEBP => ['webp', 'image/webp']];
    if ($info === false || !isset($types[$info[2]])) {
        relationships_respond(400, ['ok' => false, 'error' => 'That file is not a PNG, JPEG, GIF or WebP picture.']);
    }
    [$ext, $mime] = $types[$info[2]];
    $dir = checkin_report_image_dir($customerId);
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        relationships_respond(500, ['ok' => false, 'error' => 'Could not create the picture folder.']);
    }
    $stored = date('Ymd-His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
        relationships_respond(500, ['ok' => false, 'error' => 'Could not save the picture.']);
    }
    $orig = mb_substr(trim(basename(str_replace('\\', '/', (string) $file['name']))), 0, 200);
    $pdo->prepare('INSERT INTO checkin_report_images (customer_id, stored_filename, mime, size_bytes, width, height, original_filename, uploaded_by_name)
                   VALUES (:c, :s, :m, :z, :w, :h, :o, :u)')
        ->execute([':c' => $customerId, ':s' => $stored, ':m' => $mime, ':z' => $size, ':w' => (int) $info[0], ':h' => (int) $info[1], ':o' => $orig, ':u' => $user['name']]);
    $id = (int) $pdo->lastInsertId();
    relationships_respond(200, ['ok' => true, 'image' => ['id' => $id, 'url' => 'api/checkin-reports.php?action=image&id=' . $id, 'width' => (int) $info[0], 'height' => (int) $info[1]]]);
}

$data = relationships_read_json_body(2 * 1024 * 1024);

if ($action === 'save') {
    $title = trim((string) ($data['title'] ?? ''));
    if ($title === '') {
        $title = 'Customer Check-in Report';
    }
    $title = mb_substr($title, 0, 200);
    $state = $data['state'] ?? null;
    if (!is_array($state) || !isset($state['blocks']) || !is_array($state['blocks'])) {
        relationships_respond(400, ['ok' => false, 'error' => 'The report could not be read.']);
    }
    if (count($state['blocks']) > 60) {
        relationships_respond(400, ['ok' => false, 'error' => 'A report can hold up to 60 elements.']);
    }
    $stateJson = json_encode($state);
    if ($stateJson === false || strlen($stateJson) > 1024 * 1024) {
        relationships_respond(400, ['ok' => false, 'error' => 'The report is too large to save.']);
    }

    $id = (int) ($data['id'] ?? 0);
    if ($id > 0) {
        $row = checkin_report_load($pdo, $allowedTerritories, $id);
        $pdo->prepare("UPDATE checkin_reports SET title = :t, state = :s, updated_by_name = :u, updated_at = datetime('now') WHERE id = :id")
            ->execute([':t' => $title, ':s' => $stateJson, ':u' => $user['name'], ':id' => $id]);
    } else {
        $customerId = (int) ($data['customer_id'] ?? 0);
        if ($customerId <= 0) {
            relationships_respond(400, ['ok' => false, 'error' => 'Missing customer_id.']);
        }
        checkin_report_require_customer($pdo, $allowedTerritories, $customerId);
        $pdo->prepare('INSERT INTO checkin_reports (customer_id, title, state, created_by_user_id, created_by_name, updated_by_name)
                       VALUES (:c, :t, :s, :uid, :u, :u2)')
            ->execute([':c' => $customerId, ':t' => $title, ':s' => $stateJson, ':uid' => (int) $user['id'], ':u' => $user['name'], ':u2' => $user['name']]);
        $id = (int) $pdo->lastInsertId();
    }
    $row = checkin_report_load($pdo, $allowedTerritories, $id);
    relationships_respond(200, ['ok' => true, 'report' => checkin_report_row($row, false)]);
}

if ($action === 'delete') {
    $row = checkin_report_load($pdo, $allowedTerritories, (int) ($data['id'] ?? 0));
    $pdo->prepare("UPDATE checkin_reports SET deleted_at = datetime('now') WHERE id = :id")->execute([':id' => (int) $row['id']]);
    relationships_respond(200, ['ok' => true]);
}

if ($action === 'mark_final') {
    $row = checkin_report_load($pdo, $allowedTerritories, (int) ($data['id'] ?? 0));
    $docId = (int) ($data['document_id'] ?? 0);
    $doc = $pdo->prepare('SELECT id FROM customer_documents WHERE id = :d AND customer_id = :c');
    $doc->execute([':d' => $docId, ':c' => (int) $row['customer_id']]);
    if ($doc->fetch() === false) {
        relationships_respond(400, ['ok' => false, 'error' => 'That document does not belong to this customer.']);
    }
    $format = in_array($data['format'] ?? '', ['pdf', 'docx', 'pptx'], true) ? $data['format'] : null;
    $pdo->prepare("UPDATE checkin_reports SET final_document_id = :d, final_format = :f, final_saved_at = datetime('now'), final_saved_by_name = :u WHERE id = :id")
        ->execute([':d' => $docId, ':f' => $format, ':u' => $user['name'], ':id' => (int) $row['id']]);
    $row = checkin_report_load($pdo, $allowedTerritories, (int) $row['id']);
    relationships_respond(200, ['ok' => true, 'report' => checkin_report_row($row, false)]);
}

relationships_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

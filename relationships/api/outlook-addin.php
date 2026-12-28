<?php
declare(strict_types=1);

/**
 * relationships/api/outlook-addin.php
 *
 * Backend for the "Relationships Hub" Outlook add-in (outlook-addin/,
 * added 2026-11-12 per Michael -- see claude/relationships-outlook-addin-plan.md
 * for the full product design). A rep reading an email in Outlook can,
 * from the add-in's task pane:
 *   - match/search for the customer that email belongs to,
 *   - file the email's real attachments as Documents under that customer
 *     ("File as Document(s)" -- rep picks which attachments),
 *   - create a Meeting (with a date+time, optional notes pulled from the
 *     email body, and the email itself auto-filed as a Document), or
 *   - create a To-Do (a quick "Create a to-do?" confirm + a date, with
 *     the email auto-filed as a Document and attached to that to-do).
 *
 * AUTH: unlike every other relationships/api/*.php endpoint, this one
 * accepts an add-in bearer token in addition to the normal shared session
 * cookie -- see relationships_require_login_or_bearer() in _util.php for
 * why (the add-in's task pane runs in Outlook's own sandboxed webview,
 * which doesn't reliably see this site's session cookie). Territory
 * scoping is therefore computed directly from $user's email
 * (relationships_allowed_territories_for_email()), NOT
 * relationships_allowed_territories($pdo) -- that second form reads
 * $_SESSION itself and would silently come back "unrestricted" for a
 * bearer-authed request with no session, which would be a real privilege
 * escalation for any rep who IS supposed to be territory-restricted.
 *
 * GET  ?action=me
 *   -> { ok: true, user: { id, name, email } }
 *
 * GET  ?action=roster
 *   -> { ok: true, roster: [...names, A to Z...] } -- the fixed roster
 *      (relationships_todo_roster(), catalog.php) plus every active
 *      CodeBlue ConnectWise member (relationships_todo_assignees(),
 *      cw-members-core.php, 2026-12-07), for the "Assigned to" dropdown
 *      on Create a To-Do.
 *
 * GET  ?action=match&email=someone@customer.com
 *   Exact (case-insensitive) match against contacts.email, territory-
 *   scoped. A restricted rep never even learns a matching customer
 *   exists outside their territories -- the territory filter is applied
 *   IN the match query itself, not as a later visibility check.
 *   -> { ok: true, customer: { id, name } | null }
 *
 * GET  ?action=search&q=some+text
 *   Customer-name / contact-name / contact-email substring search (for
 *   when ?action=match finds nothing), same territory scoping. Up to 20
 *   results.
 *   -> { ok: true, customers: [ { id, name }, ... ] }
 *
 * POST ?action=create_meeting
 *   { customer_id, subject?, meeting_date: "YYYY-MM-DD", meeting_time?: "HH:MM",
 *     notes?, email_subject?, email_sender_name?, email_sender_email?,
 *     email_received_at?, email_body_text? }
 *   Files the email as a Document (relationships_outlook_addin_file_email_snapshot()
 *   below), then calls relationships_meetings_create() from
 *   meetings-core.php with source_email_document_id set to it. subject
 *   falls back to email_subject when blank -- the rep can always retype
 *   it in the task pane first.
 *   -> { ok: true, meeting: {...} } (same shape as meetings.php's own
 *      create_meeting)
 *
 * POST ?action=create_todo
 *   { customer_id, description?, assigned_to_name, due_date?,
 *     email_subject?, email_sender_name?, email_sender_email?,
 *     email_received_at?, email_body_text? }
 *   Files the email as a Document, finds-or-creates this customer's
 *   invisible "Email To-Dos" placeholder meeting
 *   (relationships_meetings_email_todos_meeting_id() in
 *   meetings-core.php), then calls relationships_meetings_add_task() with
 *   attached_document_id set to it. description falls back to an
 *   auto-built "Follow up: <subject> (from <sender>)" when blank -- per
 *   Michael, the rep can edit this before saving; it's a starting point,
 *   not a forced value.
 *   -> { ok: true, task: {...} } (same shape as meetings.php's own
 *      add_task)
 *
 * POST ?action=file_documents
 *   multipart/form-data: customer_id, category?, files[] (one or more --
 *   the rep's picked attachments from the email)
 *   Every file is validated (extension/size/magic-byte, same rules as
 *   documents.php's own upload) BEFORE any of them is saved, so a bad
 *   file later in the batch can't leave earlier ones already filed while
 *   the request still errors out.
 *   -> { ok: true, documents: [ {...}, ... ] } (same row shape as
 *      documents.php's own upload)
 *
 * GET  ?action=upload_search&q=some+text&dept=company|ticket|project
 *   "Upload Files to ConnectWise" (added 2026-12-03 per Michael) customer
 *   picker: name search over real ConnectWise companies only (never demo
 *   rows or the 'excluded' bucket); dept=company narrows it to ACTIVE
 *   companies. Same territory scoping. Up to 25 results.
 *   -> { ok: true, customers: [ { id, name, bucket }, ... ] }
 *
 * GET  ?action=open_items&customer_id=N&dept=ticket|project
 *   That customer's OPEN service tickets (closedFlag=false) or open
 *   projects (closed statuses dropped), read live from ConnectWise.
 *   -> { ok: true, items: [ { id, title, status, board, date }, ... ] }
 *
 * POST ?action=upload_to_cw
 *   multipart/form-data: customer_id, dept, record_id (ticket/project id),
 *   category? (company only), email_subject?, files[]
 *   Attaches every file to the ConnectWise Company / Ticket / Project
 *   (POST /system/documents). Ticket/project ownership is re-checked
 *   against ConnectWise server-side. Company uploads go through the normal
 *   Documents pipeline (so they also appear in Relationships' Documents
 *   card); ticket/project uploads go straight to ConnectWise. All files
 *   are validated before any is sent.
 *   -> { ok: true, target: { dept, label }, files: [ { name, status:
 *        'uploaded'|'failed', error } ], uploaded: N, failed: N }
 *
 * POST ?action=outgrow
 *   { email_body_text }
 *   "OutGrow!" (added 2026-11-13 per Michael) -- reads the OPEN EMAIL'S
 *   text the exact same way relationships/api/outgrow-ticket.php reads a
 *   pasted ConnectWise "OutGrow Action" ticket (same parser, same Last
 *   OutGrow Touch update, same pre-filled Formstack link): this just
 *   substitutes the email body for the paste box. Independent of
 *   customer_id/the matched-customer flow above -- the company comes
 *   straight out of the parsed text's "Company:" line, same as the web
 *   app's standalone "Ticket -> OutGrow" page. Uses $allowedTerritories
 *   (not relationships_allowed_territories($pdo)) for the Last OutGrow
 *   Touch write's territory check, for the same bearer-auth reason as
 *   everywhere else in this file.
 *   -> { ok: true, values: {...}, warnings: [...], formstack_url: "...",
 *        touch: {...} } (same shape as outgrow-ticket.php) or
 *      { ok: false, error: "..." } (text didn't look like a ticket)
 */

require_once __DIR__ . '/_util.php';
require_once __DIR__ . '/territory-access.php';
require_once __DIR__ . '/documents-core.php';
require_once __DIR__ . '/meetings-core.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/cw-members-core.php';
require_once __DIR__ . '/connectwise-outgrow.php';
require_once __DIR__ . '/outgrow-ticket-parse.php';
require_once __DIR__ . '/outgrow-ticket-touch.php';

$pdo = relationships_db();
$user = relationships_require_login_or_bearer($pdo);
$allowedTerritories = relationships_allowed_territories_for_email($pdo, (string) $user['email']);

$action = $_GET['action'] ?? '';

/**
 * Builds a small plain-text snapshot of the email behind a Create-a-
 * Meeting/Create-a-To-Do action (From/Date/Subject header lines + the
 * body text) and files it as a Document under $customerId through the
 * exact same pipeline documents.php's own upload action uses (see
 * documents-core.php) -- this is NOT a true .eml MIME file, just enough
 * of a plain-text record to open later and see what the email said.
 * Returns the new Document's id, or null if there was nothing worth
 * filing (no subject AND no body text -- shouldn't normally happen, since
 * every real email has at least a subject, but this is called on every
 * Create-a-Meeting/Create-a-To-Do regardless, so it degrades rather than
 * erroring out of the whole action over a missing snapshot).
 */
function relationships_outlook_addin_file_email_snapshot(
    PDO $pdo,
    int $customerId,
    array $user,
    string $emailSubject,
    string $emailSenderName,
    string $emailSenderEmail,
    string $emailReceivedAt,
    string $emailBodyText,
    string $category
): ?int {
    $emailSubject = trim($emailSubject);
    $emailBodyText = trim($emailBodyText);
    if ($emailSubject === '' && $emailBodyText === '') {
        return null;
    }

    $fromLine = trim($emailSenderName . ($emailSenderEmail !== '' ? ' <' . $emailSenderEmail . '>' : ''));
    $lines = [];
    $lines[] = 'From: ' . ($fromLine !== '' ? $fromLine : '(unknown sender)');
    if (trim($emailReceivedAt) !== '') {
        $lines[] = 'Date: ' . trim($emailReceivedAt);
    }
    $lines[] = 'Subject: ' . ($emailSubject !== '' ? $emailSubject : '(no subject)');
    $lines[] = '';
    $lines[] = $emailBodyText !== '' ? $emailBodyText : '(no body text)';
    $snapshot = implode("\n", $lines) . "\n";

    $tmpPath = tempnam(sys_get_temp_dir(), 'addin_email_');
    if ($tmpPath === false || file_put_contents($tmpPath, $snapshot) === false) {
        relationships_respond(500, ['ok' => false, 'error' => 'Could not prepare the email snapshot to file as a Document.']);
    }

    // A short, filesystem-safe name derived from the subject -- this is
    // only ever shown as the Document's "original filename," never
    // parsed back, so it just needs to be legible and valid.
    $safeSubject = (string) preg_replace('/[^A-Za-z0-9 _-]/', '', $emailSubject);
    $safeSubject = trim($safeSubject);
    if ($safeSubject === '') {
        $safeSubject = 'email';
    }
    $originalName = mb_substr($safeSubject, 0, 80) . '.txt';

    $ext = relationships_document_validate_file($originalName, strlen($snapshot), $tmpPath);
    $storedName = relationships_document_place_file($customerId, $ext, $tmpPath, false);
    $doc = relationships_document_insert_and_push(
        $pdo, $customerId, $originalName, $storedName, strlen($snapshot), $category, (int) $user['id'], $user['name']
    );

    return $doc['id'];
}

// ---- "Upload Files to ConnectWise" (added 2026-12-03 per Michael) -------
//
// Rep types a customer's name, picks a department -- Company, Service
// Ticket or Project -- then (for Ticket/Project) one of that company's
// OPEN tickets/projects, and the picked files (email attachments and/or
// files from their computer) are attached to that ConnectWise record via
// POST /system/documents (relationships_cw_upload_document(), the same
// call Documents already uses for Company attachments -- only the
// recordType/recordId differ).

function relationships_outlook_addin_upload_depts(): array
{
    // dept key => ConnectWise /system/documents recordType
    return ['company' => 'Company', 'ticket' => 'Ticket', 'project' => 'Project'];
}

function relationships_outlook_addin_require_dept(string $dept): string
{
    if (!isset(relationships_outlook_addin_upload_depts()[$dept])) {
        relationships_respond(400, ['ok' => false, 'error' => 'Choose Company, Service Ticket or Project.']);
    }
    return $dept;
}

/**
 * The customer's ConnectWise Company id (as an int, so it's always safe to
 * drop straight into a "conditions" string), after the usual territory
 * scope check. Responds 422 if this customer isn't a real ConnectWise
 * company (demo row, or never synced).
 */
function relationships_outlook_addin_cw_company_id(PDO $pdo, ?array $allowedTerritories, int $customerId): int
{
    if ($customerId <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing/invalid customer_id.']);
    }
    relationships_documents_require_customer_in_scope($pdo, $allowedTerritories, $customerId);
    $stmt = $pdo->prepare('SELECT connectwise_id, is_mock FROM customers WHERE id = :id');
    $stmt->execute([':id' => $customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $cwId = $row !== false ? (int) trim((string) ($row['connectwise_id'] ?? '')) : 0;
    if ($row === false || (int) ($row['is_mock'] ?? 0) === 1 || $cwId <= 0) {
        relationships_respond(422, ['ok' => false, 'error' => 'This customer has no ConnectWise company to attach to.']);
    }
    return $cwId;
}

/**
 * id => closedFlag for every ConnectWise project status. Same approach
 * (and same fail-open fallback) as relationships_projects_status_closed_map()
 * in projects.php -- duplicated rather than required because projects.php
 * runs its own top-level login/dispatch code.
 */
function relationships_outlook_addin_project_status_closed_map(): array
{
    try {
        $statuses = relationships_cw_request('/project/statuses', ['pageSize' => '200']);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($statuses as $s) {
        if (isset($s['id'])) {
            $out[(int) $s['id']] = !empty($s['closedFlag']);
        }
    }
    return $out;
}

/** Open service tickets for one ConnectWise company, newest first. */
function relationships_outlook_addin_open_tickets(int $cwCompanyId): array
{
    $rows = relationships_cw_list(
        '/service/tickets',
        "company/id=$cwCompanyId and closedFlag=false",
        ['id', 'summary', 'status', 'board', 'dateEntered', '_info'],
        200
    );
    $items = array_map(static function (array $t): array {
        $date = $t['dateEntered'] ?? ($t['_info']['dateEntered'] ?? null);
        return [
            'id' => (int) ($t['id'] ?? 0),
            'title' => (string) ($t['summary'] ?? ''),
            'status' => is_array($t['status'] ?? null) ? (string) ($t['status']['name'] ?? '') : '',
            'board' => is_array($t['board'] ?? null) ? (string) ($t['board']['name'] ?? '') : '',
            'date' => $date !== null ? substr((string) $date, 0, 10) : null,
        ];
    }, $rows);
    $items = array_values(array_filter($items, static fn (array $i): bool => $i['id'] > 0));
    usort($items, static fn (array $a, array $b): int => $b['id'] <=> $a['id']);
    return $items;
}

/** Open (not-closed) projects for one ConnectWise company, newest first. */
function relationships_outlook_addin_open_projects(int $cwCompanyId): array
{
    $rows = relationships_cw_list(
        '/project/projects',
        "company/id=$cwCompanyId",
        ['id', 'name', 'status', 'board', 'closedFlag', 'estimatedStart'],
        200
    );
    $closedByStatus = null; // only fetched if some project lacks its own closedFlag
    $items = [];
    foreach ($rows as $p) {
        $id = (int) ($p['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $statusName = is_array($p['status'] ?? null) ? (string) ($p['status']['name'] ?? '') : '';
        if (array_key_exists('closedFlag', $p)) {
            $isClosed = !empty($p['closedFlag']);
        } else {
            if ($closedByStatus === null) {
                $closedByStatus = relationships_outlook_addin_project_status_closed_map();
            }
            $statusId = isset($p['status']['id']) ? (int) $p['status']['id'] : null;
            $isClosed = $statusId !== null && isset($closedByStatus[$statusId])
                ? $closedByStatus[$statusId]
                : (stripos($statusName, 'closed') !== false);
        }
        if ($isClosed) {
            continue;
        }
        $items[] = [
            'id' => $id,
            'title' => (string) ($p['name'] ?? ''),
            'status' => $statusName,
            'board' => is_array($p['board'] ?? null) ? (string) ($p['board']['name'] ?? '') : '',
            'date' => isset($p['estimatedStart']) ? substr((string) $p['estimatedStart'], 0, 10) : null,
        ];
    }
    usort($items, static fn (array $a, array $b): int => $b['id'] <=> $a['id']);
    return $items;
}

/**
 * Re-reads the picked ticket/project from ConnectWise and confirms it
 * really belongs to $cwCompanyId -- never trust the record id the task
 * pane sent, or a rep could attach files to another territory's ticket
 * just by changing a number. Returns a display label for it.
 */
function relationships_outlook_addin_verify_record(string $dept, int $recordId, int $cwCompanyId): string
{
    if ($recordId <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Choose a ' . ($dept === 'ticket' ? 'service ticket' : 'project') . ' first.']);
    }
    $path = $dept === 'ticket' ? "/service/tickets/$recordId" : "/project/projects/$recordId";
    try {
        $rec = relationships_cw_request($path, ['fields' => $dept === 'ticket' ? 'id,summary,company' : 'id,name,company']);
    } catch (Throwable $e) {
        relationships_respond(404, ['ok' => false, 'error' => 'Could not find that ' . ($dept === 'ticket' ? 'ticket' : 'project') . ' in ConnectWise.']);
    }
    if ((int) ($rec['company']['id'] ?? 0) !== $cwCompanyId) {
        relationships_respond(403, ['ok' => false, 'error' => 'That ' . ($dept === 'ticket' ? 'ticket' : 'project') . ' doesn\'t belong to this customer.']);
    }
    $name = (string) ($dept === 'ticket' ? ($rec['summary'] ?? '') : ($rec['name'] ?? ''));
    return ($dept === 'ticket' ? 'Ticket #' : 'Project #') . $recordId . ($name !== '' ? ' — ' . $name : '');
}

/**
 * Validates EVERY file in $_FILES['files'] (extension/size/magic-byte,
 * documents-core.php's rules) before any of them is saved/sent, so a bad
 * file later in the batch can't leave earlier ones already attached while
 * the request still errors out. Returns [ [name, tmp, size, ext], ... ].
 */
function relationships_outlook_addin_validated_uploads(): array
{
    $files = $_FILES['files'] ?? null;
    if (!is_array($files) || !isset($files['name']) || !is_array($files['name']) || count($files['name']) === 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'No files received.']);
    }
    $out = [];
    $count = count($files['name']);
    for ($i = 0; $i < $count; $i++) {
        $name = trim(basename(str_replace('\\', '/', (string) $files['name'][$i])));
        $err = (int) $files['error'][$i];
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            relationships_respond(400, ['ok' => false, 'error' => '"' . $name . '" is too large for the server to accept.']);
        }
        if ($err !== UPLOAD_ERR_OK) {
            relationships_respond(400, ['ok' => false, 'error' => 'Upload failed for "' . $name . '" (error code ' . $err . ').']);
        }
        $ext = relationships_document_validate_file($name, (int) $files['size'][$i], (string) $files['tmp_name'][$i]);
        $out[] = ['name' => $name, 'tmp' => (string) $files['tmp_name'][$i], 'size' => (int) $files['size'][$i], 'ext' => $ext];
    }
    return $out;
}

if ($action === 'me') {
    relationships_respond(200, ['ok' => true, 'user' => $user]);
}

if ($action === 'roster') {
    // The same fixed 7-name assignee roster the web app's own to-do
    // pickers use (relationships_todo_roster(), catalog.php) -- the
    // task pane's "Assigned to" dropdown on Create a To-Do was calling
    // this action already, but it was never implemented here, so the
    // dropdown always came back empty and a to-do could never be saved.
    //
    // 2026-12-07 (Michael): "Every connectwise user should be listed when creating To-Do's ... every
    // CodeBlue employee with a ConnectWise account." Now the fixed roster PLUS every active CodeBlue
    // ConnectWise member (cw-members-core.php), A to Z. The member list is cached and refreshed here
    // when it's more than 12 hours old (and nightly by connectwise-cron.php).
    //
    // 2026-12-28: answer from the cache FIRST, then refresh. Refreshing first made the dropdown wait
    // on ConnectWise (up to 3 one-minute tries), which left it empty in the add-in.
    $finish = function_exists('fastcgi_finish_request') ? 'fastcgi_finish_request'
        : (function_exists('litespeed_finish_request') ? 'litespeed_finish_request' : null);
    if ($finish === null) {
        // This PHP can't answer early: only make the rep wait when there is no cached list at all.
        if (!relationships_cw_members_cached($pdo)) {
            relationships_cw_members_refresh_if_stale($pdo);
        }
        relationships_respond(200, ['ok' => true, 'roster' => relationships_todo_assignees($pdo)]);
    }
    ignore_user_abort(true);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'roster' => relationships_todo_assignees($pdo)]);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close(); // don't hold the rep's session while ConnectWise answers
    }
    $finish();
    relationships_cw_members_refresh_if_stale($pdo);
    exit;
}

if ($action === 'match') {
    $email = trim((string) ($_GET['email'] ?? ''));
    if ($email === '' || !str_contains($email, '@')) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing/invalid email.']);
    }

    $sql = 'SELECT c.id, c.name
            FROM contacts ct
            JOIN customers c ON c.id = ct.customer_id
            WHERE LOWER(ct.email) = LOWER(:email)';
    $params = [':email' => $email];
    if ($allowedTerritories !== null) {
        // Applied directly in the match query, not as a later visibility
        // check -- a restricted rep should never even learn that a
        // matching customer exists outside their assigned territories.
        $filter = relationships_territory_filter_sql($allowedTerritories, 'c');
        $sql .= ' ' . $filter['sql'];
        $params = array_merge($params, $filter['params']);
    }
    $sql .= ' LIMIT 1';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    relationships_respond(200, [
        'ok' => true,
        'customer' => $row !== false ? ['id' => (int) $row['id'], 'name' => $row['name']] : null,
    ]);
}

if ($action === 'search') {
    $q = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) {
        relationships_respond(200, ['ok' => true, 'customers' => []]);
    }
    $like = '%' . $q . '%';

    $sql = 'SELECT DISTINCT c.id, c.name
            FROM customers c
            LEFT JOIN contacts ct ON ct.customer_id = c.id
            WHERE (c.name LIKE :q1 OR ct.first_name LIKE :q2 OR ct.last_name LIKE :q3 OR ct.email LIKE :q4)';
    $params = [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like];
    if ($allowedTerritories !== null) {
        $filter = relationships_territory_filter_sql($allowedTerritories, 'c');
        $sql .= ' ' . $filter['sql'];
        $params = array_merge($params, $filter['params']);
    }
    $sql .= ' ORDER BY c.name ASC LIMIT 20';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $customers = array_map(
        static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name']],
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );
    relationships_respond(200, ['ok' => true, 'customers' => $customers]);
}

if ($action === 'upload_search') {
    // Customer-name search for "Upload Files to ConnectWise". Only real
    // ConnectWise companies (something to attach to), never the hidden
    // 'excluded' bucket; for the Company department, only ACTIVE
    // companies (cw_bucket NULL = not yet classified, treated as active
    // everywhere else in Relationships too).
    $q = trim((string) ($_GET['q'] ?? ''));
    $dept = (string) ($_GET['dept'] ?? 'company');
    relationships_outlook_addin_require_dept($dept);
    if (mb_strlen($q) < 2) {
        relationships_respond(200, ['ok' => true, 'customers' => []]);
    }
    $like = '%' . $q . '%';
    $sql = "SELECT c.id, c.name, c.cw_bucket
            FROM customers c
            WHERE c.name LIKE :q
              AND c.is_mock = 0
              AND TRIM(COALESCE(c.connectwise_id, '')) <> ''
              AND COALESCE(c.cw_bucket, 'active') <> 'excluded'";
    $params = [':q' => $like];
    if ($dept === 'company') {
        $sql .= " AND COALESCE(c.cw_bucket, 'active') = 'active'";
    }
    if ($allowedTerritories !== null) {
        $filter = relationships_territory_filter_sql($allowedTerritories, 'c');
        $sql .= ' ' . $filter['sql'];
        $params = array_merge($params, $filter['params']);
    }
    $sql .= ' ORDER BY c.name ASC LIMIT 25';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $customers = array_map(
        static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name'], 'bucket' => $r['cw_bucket'] ?? 'active'],
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );
    relationships_respond(200, ['ok' => true, 'customers' => $customers]);
}

if ($action === 'open_items') {
    // Open service tickets or open projects for one customer, read live
    // from ConnectWise (not a synced copy) so a ticket opened a minute ago
    // is already pickable.
    $dept = (string) ($_GET['dept'] ?? '');
    relationships_outlook_addin_require_dept($dept);
    if ($dept === 'company') {
        relationships_respond(400, ['ok' => false, 'error' => 'Company uploads have no item to pick.']);
    }
    $cwCompanyId = relationships_outlook_addin_cw_company_id($pdo, $allowedTerritories, (int) ($_GET['customer_id'] ?? 0));
    try {
        $items = $dept === 'ticket'
            ? relationships_outlook_addin_open_tickets($cwCompanyId)
            : relationships_outlook_addin_open_projects($cwCompanyId);
    } catch (Throwable $e) {
        error_log('[outlook-addin/open_items] ' . $e->getMessage());
        relationships_respond(502, ['ok' => false, 'error' => 'Could not load ' . ($dept === 'ticket' ? 'service tickets' : 'projects') . ' from ConnectWise. Please try again.']);
    }
    relationships_respond(200, ['ok' => true, 'items' => $items]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    relationships_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

if ($action === 'create_meeting') {
    $data = relationships_read_json_body();
    $customerId = (int) ($data['customer_id'] ?? 0);
    if ($customerId <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing/invalid customer_id.']);
    }
    // Scope-check up front -- the email snapshot below files a Document
    // against this customer BEFORE relationships_meetings_create() gets
    // a chance to run its own (identical) check.
    relationships_documents_require_customer_in_scope($pdo, $allowedTerritories, $customerId);

    $emailSubject = (string) ($data['email_subject'] ?? '');
    $emailSenderName = (string) ($data['email_sender_name'] ?? '');
    $emailSenderEmail = (string) ($data['email_sender_email'] ?? '');
    $emailReceivedAt = (string) ($data['email_received_at'] ?? '');
    $emailBodyText = (string) ($data['email_body_text'] ?? '');

    $sourceEmailDocumentId = relationships_outlook_addin_file_email_snapshot(
        $pdo, $customerId, $user, $emailSubject, $emailSenderName, $emailSenderEmail, $emailReceivedAt, $emailBodyText, 'Meeting Notes'
    );

    $subject = trim((string) ($data['subject'] ?? ''));
    if ($subject === '') {
        $subject = trim($emailSubject);
    }

    $result = relationships_meetings_create($pdo, $user, $allowedTerritories, [
        'customer_id' => $customerId,
        'subject' => $subject,
        'meeting_date' => $data['meeting_date'] ?? '',
        'meeting_time' => $data['meeting_time'] ?? null,
        'notes' => $data['notes'] ?? '',
        'source_email_document_id' => $sourceEmailDocumentId,
    ]);
    relationships_respond(200, $result);
}

if ($action === 'create_todo') {
    $data = relationships_read_json_body();
    $customerId = (int) ($data['customer_id'] ?? 0);
    if ($customerId <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing/invalid customer_id.']);
    }
    relationships_documents_require_customer_in_scope($pdo, $allowedTerritories, $customerId);

    $emailSubject = (string) ($data['email_subject'] ?? '');
    $emailSenderName = (string) ($data['email_sender_name'] ?? '');
    $emailSenderEmail = (string) ($data['email_sender_email'] ?? '');
    $emailReceivedAt = (string) ($data['email_received_at'] ?? '');
    $emailBodyText = (string) ($data['email_body_text'] ?? '');

    $attachedDocumentId = relationships_outlook_addin_file_email_snapshot(
        $pdo, $customerId, $user, $emailSubject, $emailSenderName, $emailSenderEmail, $emailReceivedAt, $emailBodyText, 'General'
    );

    $meetingId = relationships_meetings_email_todos_meeting_id($pdo, $customerId, $user);

    $description = trim((string) ($data['description'] ?? ''));
    if ($description === '') {
        // Auto-built starting point, not a forced value -- per Michael,
        // the rep can edit this in the task pane before saving.
        $trimmedSubject = trim($emailSubject);
        $description = 'Follow up';
        if ($trimmedSubject !== '') {
            $description .= ' on: ' . $trimmedSubject;
        }
        if (trim($emailSenderName) !== '') {
            $description .= ' (from ' . trim($emailSenderName) . ')';
        }
    }

    $result = relationships_meetings_add_task($pdo, $user, $allowedTerritories, [
        'meeting_id' => $meetingId,
        'description' => $description,
        'assigned_to_name' => (string) ($data['assigned_to_name'] ?? ''),
        'due_date' => $data['due_date'] ?? null,
        'attached_document_id' => $attachedDocumentId,
    ]);
    relationships_respond(200, $result);
}

if ($action === 'file_documents') {
    $customerId = (int) ($_POST['customer_id'] ?? 0);
    if ($customerId <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing/invalid customer_id.']);
    }
    relationships_documents_require_customer_in_scope($pdo, $allowedTerritories, $customerId);

    $category = trim((string) ($_POST['category'] ?? 'General'));
    if (!in_array($category, relationships_document_categories(), true)) {
        $category = 'General';
    }

    // The task pane sends one or more picked attachments as files[] --
    // same validation documents.php's own single-file upload uses,
    // looped. PHP collects a files[] multi-upload as parallel arrays
    // under $_FILES['files']['name'][i], ['size'][i], etc.
    $files = $_FILES['files'] ?? null;
    if (!is_array($files) || !isset($files['name']) || !is_array($files['name']) || count($files['name']) === 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'No files received.']);
    }

    $count = count($files['name']);

    // Pass 1: validate EVERY file (extension/size/magic-byte) before
    // placing/saving any of them -- a bad file later in the batch must
    // not leave earlier ones already filed while the request as a whole
    // still errors out.
    $exts = [];
    for ($i = 0; $i < $count; $i++) {
        if ((int) $files['error'][$i] === UPLOAD_ERR_INI_SIZE || (int) $files['error'][$i] === UPLOAD_ERR_FORM_SIZE) {
            relationships_respond(400, ['ok' => false, 'error' => '"' . $files['name'][$i] . '" is too large for the server to accept.']);
        }
        if ((int) $files['error'][$i] !== UPLOAD_ERR_OK) {
            relationships_respond(400, ['ok' => false, 'error' => 'Upload failed for "' . $files['name'][$i] . '" (error code ' . (int) $files['error'][$i] . ').']);
        }
        $originalName = trim(basename(str_replace('\\', '/', (string) $files['name'][$i])));
        $exts[$i] = relationships_document_validate_file($originalName, (int) $files['size'][$i], $files['tmp_name'][$i]);
    }

    // Pass 2: now actually place + save each one.
    $documents = [];
    for ($i = 0; $i < $count; $i++) {
        $originalName = trim(basename(str_replace('\\', '/', (string) $files['name'][$i])));
        $storedName = relationships_document_place_file($customerId, $exts[$i], $files['tmp_name'][$i], true);
        $documents[] = relationships_document_insert_and_push(
            $pdo, $customerId, $originalName, $storedName, (int) $files['size'][$i], $category, (int) $user['id'], $user['name']
        );
    }

    relationships_respond(200, ['ok' => true, 'documents' => $documents]);
}

if ($action === 'upload_to_cw') {
    // multipart/form-data: customer_id, dept (company|ticket|project),
    // record_id (ticket/project id; ignored for company), category?
    // (company only), email_subject? (for the ConnectWise description),
    // files[].
    $dept = relationships_outlook_addin_require_dept((string) ($_POST['dept'] ?? ''));
    $customerId = (int) ($_POST['customer_id'] ?? 0);
    $cwCompanyId = relationships_outlook_addin_cw_company_id($pdo, $allowedTerritories, $customerId);

    $label = 'Company';
    $recordId = $cwCompanyId;
    if ($dept !== 'company') {
        $recordId = (int) ($_POST['record_id'] ?? 0);
        $label = relationships_outlook_addin_verify_record($dept, $recordId, $cwCompanyId);
    }

    $uploads = relationships_outlook_addin_validated_uploads();

    $emailSubject = trim((string) ($_POST['email_subject'] ?? ''));
    $description = 'Uploaded from Outlook (Relationships Hub) by ' . $user['name'];
    if ($emailSubject !== '') {
        $description .= ' — email: "' . $emailSubject . '"';
    }
    $description = mb_substr($description, 0, 250);

    $results = [];
    if ($dept === 'company') {
        // Company uploads go through the normal Documents pipeline, so
        // they also show up in the customer's Documents card in
        // Relationships, exactly like File as Document(s) always did.
        $category = trim((string) ($_POST['category'] ?? 'General'));
        if (!in_array($category, relationships_document_categories(), true)) {
            $category = 'General';
        }
        foreach ($uploads as $u) {
            $storedName = relationships_document_place_file($customerId, $u['ext'], $u['tmp'], true);
            $doc = relationships_document_insert_and_push(
                $pdo, $customerId, $u['name'], $storedName, $u['size'], $category, (int) $user['id'], $user['name']
            );
            $results[] = [
                'name' => $u['name'],
                'status' => (string) ($doc['cw_upload_status'] ?? 'failed'),
                'error' => $doc['cw_upload_error'] ?? null,
            ];
        }
    } else {
        // Tickets/projects: straight to ConnectWise. Each file is tried
        // independently so one ConnectWise hiccup doesn't lose the rest.
        $recordType = relationships_outlook_addin_upload_depts()[$dept];
        $types = relationships_document_types();
        foreach ($uploads as $u) {
            @set_time_limit(280);
            try {
                relationships_cw_upload_document(
                    $recordType,
                    (string) $recordId,
                    mb_substr($u['name'], 0, 100),
                    $u['tmp'],
                    $u['name'],
                    $description,
                    $types[$u['ext']] ?? 'application/octet-stream'
                );
                $results[] = ['name' => $u['name'], 'status' => 'uploaded', 'error' => null];
            } catch (Throwable $e) {
                error_log('[outlook-addin/upload_to_cw] ' . $recordType . ' ' . $recordId . ' "' . $u['name'] . '": ' . $e->getMessage());
                $results[] = ['name' => $u['name'], 'status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)];
            }
        }
    }

    $uploaded = count(array_filter($results, static fn (array $r): bool => $r['status'] === 'uploaded'));
    relationships_respond(200, [
        'ok' => true,
        'target' => ['dept' => $dept, 'label' => $label],
        'files' => $results,
        'uploaded' => $uploaded,
        'failed' => count($results) - $uploaded,
    ]);
}

if ($action === 'outgrow') {
    $data = relationships_read_json_body();
    $text = trim((string) ($data['email_body_text'] ?? ''));
    if ($text === '') {
        relationships_respond(400, ['ok' => false, 'error' => 'No email text to read.']);
    }

    $parsed = relationships_outgrow_parse_ticket($text);
    if (!$parsed['ok']) {
        relationships_respond(422, ['ok' => false, 'error' => $parsed['error']]);
    }

    try {
        $touch = relationships_outgrow_apply_touch(
            $pdo,
            $user,
            $allowedTerritories,
            (string) $parsed['values']['company'],
            $parsed['values']['note_date'],
            static function (string $cwCompanyId, string $dateYmd): void {
                relationships_cw_outgrow_write($cwCompanyId, $dateYmd);
            }
        );
    } catch (Throwable $e) {
        error_log('[outlook-addin/outgrow] touch update failed: ' . $e->getMessage());
        $touch = ['status' => 'error', 'message' => 'Couldn’t update Last OutGrow Touch (see server log). The OutGrow form link below still works.'];
    }

    relationships_respond(200, [
        'ok' => true,
        'values' => $parsed['values'],
        'warnings' => $parsed['warnings'],
        'formstack_url' => relationships_outgrow_form_url($parsed['values']),
        'touch' => $touch,
    ]);
}

relationships_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

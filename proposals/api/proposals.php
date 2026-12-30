<?php
declare(strict_types=1);

/**
 * proposals/api/proposals.php -- the proposals themselves.
 *
 * GET  ?action=list&q=&mine=1          -> { ok, proposals:[...] }   (newest first, 200 max)
 * POST ?action=create  { type, customer_name?, title? }   -> { ok, proposal }
 * GET  ?action=get&id=N                -> { ok, proposal (full), sources, images, revisions }
 * POST ?action=save    { id, version, fields... }  -> { ok, proposal }
 *        fields: title, type, customer_name, contact_name, contact_title,
 *        sell_quote_number, rep_prompt, prefs{}, content{}
 *        409 if `version` is stale (someone else saved first).
 * POST ?action=duplicate { id }        -> { ok, proposal }   (copies sources + pictures)
 * POST ?action=delete    { id }        -> { ok }             (soft delete)
 * POST ?action=restore_revision { id, revision_id } -> { ok, proposal }
 */

require_once __DIR__ . '/sources-core.php';

$pdo = proposals_db();
$user = proposals_require_login();
$action = $_GET['action'] ?? '';

/** A generation that never came back (server restart, PHP killed) stops showing as running. */
function proposals_expire_stale_job(PDO $pdo, array $row): array
{
    if ($row['status'] === 'generating' && $row['job_started_at'] !== null && strtotime((string) $row['job_started_at']) < time() - 12 * 60) {
        $status = $row['content_json'] !== null ? 'ready' : 'error';
        $msg = 'Clyde stopped before finishing. Try again.';
        $pdo->prepare('UPDATE proposals SET status = :s, job_error = :e WHERE id = :id')->execute([':s' => $status, ':e' => $msg, ':id' => $row['id']]);
        $row['status'] = $status;
        $row['job_error'] = $msg;
    }
    return $row;
}

function proposals_full_payload(PDO $pdo, int $id): array
{
    $row = proposals_expire_stale_job($pdo, proposals_require($pdo, $id));
    $s = $pdo->prepare('SELECT * FROM sources WHERE proposal_id = :p ORDER BY id');
    $s->execute([':p' => $id]);
    $i = $pdo->prepare('SELECT * FROM images WHERE proposal_id = :p ORDER BY id');
    $i->execute([':p' => $id]);
    $r = $pdo->prepare('SELECT id, instruction, created_at, created_by_name FROM revisions WHERE proposal_id = :p ORDER BY id DESC LIMIT 30');
    $r->execute([':p' => $id]);
    return [
        'proposal' => proposals_row($row, true),
        'sources' => array_map('proposals_source_row', $s->fetchAll(PDO::FETCH_ASSOC)),
        'images' => array_map('proposals_image_row', $i->fetchAll(PDO::FETCH_ASSOC)),
        'revisions' => array_map(static fn($x) => ['id' => (int) $x['id'], 'instruction' => $x['instruction'], 'created_at' => $x['created_at'], 'created_by_name' => $x['created_by_name']], $r->fetchAll(PDO::FETCH_ASSOC)),
    ];
}

if ($action === 'list') {
    $where = ['deleted_at IS NULL'];
    $params = [];
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(title LIKE :q OR customer_name LIKE :q OR sell_quote_number LIKE :q OR created_by_name LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }
    if (($_GET['mine'] ?? '') === '1') {
        $where[] = 'created_by_email = :me';
        $params[':me'] = $user['email'];
    }
    $stmt = $pdo->prepare('SELECT * FROM proposals WHERE ' . implode(' AND ', $where) . ' ORDER BY updated_at DESC LIMIT 200');
    $stmt->execute($params);
    $rows = array_map(static fn($r) => proposals_row(proposals_expire_stale_job($pdo, $r)), $stmt->fetchAll(PDO::FETCH_ASSOC));
    proposals_respond(200, ['ok' => true, 'proposals' => $rows]);
}

if ($action === 'get') {
    proposals_respond(200, ['ok' => true] + proposals_full_payload($pdo, (int) ($_GET['id'] ?? 0)));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    proposals_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
$b = proposals_read_json_body();

if ($action === 'create') {
    $type = ($b['type'] ?? '') === 'peoplefirst' ? 'peoplefirst' : 'custom';
    $now = proposals_now();
    $stmt = $pdo->prepare('INSERT INTO proposals (title, type, customer_name, prefs_json, created_at, created_by_name, created_by_email, updated_at, updated_by_name)
        VALUES (:t, :ty, :c, :p, :now, :n, :e, :now, :n)');
    $stmt->execute([
        ':t' => mb_substr(trim((string) ($b['title'] ?? '')), 0, 140),
        ':ty' => $type,
        ':c' => mb_substr(trim((string) ($b['customer_name'] ?? '')), 0, 160),
        ':p' => json_encode(proposals_default_prefs()),
        ':now' => $now,
        ':n' => $user['name'],
        ':e' => $user['email'],
    ]);
    proposals_respond(200, ['ok' => true] + proposals_full_payload($pdo, (int) $pdo->lastInsertId()));
}

if ($action === 'save') {
    $id = (int) ($b['id'] ?? 0);
    $row = proposals_require($pdo, $id);
    // The version guard protects the proposal TEXT (content), which two
    // people could both be hand-editing. Field / preference saves are
    // last-write-wins and don't move the version.
    $hasContent = array_key_exists('content', $b) && is_array($b['content']);
    if ($hasContent && isset($b['version']) && (int) $b['version'] !== (int) $row['version']) {
        proposals_respond(409, ['ok' => false, 'error' => 'Someone else changed this proposal since you opened it. Reload to see their changes.', 'version' => (int) $row['version']]);
    }
    $sets = [];
    $params = [':id' => $id];
    $text = [
        'title' => 140, 'customer_name' => 160, 'contact_name' => 120, 'contact_title' => 120,
        'sell_quote_number' => 40, 'rep_prompt' => 6000,
    ];
    foreach ($text as $k => $max) {
        if (array_key_exists($k, $b)) {
            $sets[] = "$k = :$k";
            $params[":$k"] = mb_substr(trim((string) $b[$k]), 0, $max);
        }
    }
    if (array_key_exists('type', $b)) {
        $sets[] = 'type = :type';
        $params[':type'] = $b['type'] === 'peoplefirst' ? 'peoplefirst' : 'custom';
    }
    if (array_key_exists('prefs', $b)) {
        $sets[] = 'prefs_json = :prefs';
        $params[':prefs'] = json_encode(proposals_clean_prefs($b['prefs']));
    }
    if ($hasContent) {
        if ($row['status'] === 'generating') {
            proposals_respond(409, ['ok' => false, 'error' => 'Clyde is rewriting this proposal right now. Your edit wasn\'t saved; make it again once it finishes.']);
        }
        require_once __DIR__ . '/generate-core.php';
        $validImageIds = array_map('intval', $pdo->query('SELECT id FROM images WHERE proposal_id = ' . $id)->fetchAll(PDO::FETCH_COLUMN));
        $sets[] = 'content_json = :content';
        $params[':content'] = json_encode(proposals_normalize_content($b['content'], $validImageIds), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    if ($sets !== []) {
        $sets[] = 'updated_at = :now';
        $sets[] = 'updated_by_name = :by';
        if ($hasContent) {
            $sets[] = 'version = version + 1';
        }
        $params[':now'] = proposals_now();
        $params[':by'] = $user['name'];
        $pdo->prepare('UPDATE proposals SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
    }
    proposals_respond(200, ['ok' => true] + proposals_full_payload($pdo, $id));
}

if ($action === 'duplicate') {
    $id = (int) ($b['id'] ?? 0);
    $src = proposals_require($pdo, $id);
    $now = proposals_now();
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("INSERT INTO proposals (title, type, customer_name, contact_name, contact_title, sell_quote_number, rep_prompt, prefs_json, content_json, status, generated_at,
        created_at, created_by_name, created_by_email, updated_at, updated_by_name)
        VALUES (:t, :ty, :c, :cn, :ct, :q, :rp, :p, :cj, :st, :ga, :now, :n, :e, :now, :n)");
    $stmt->execute([
        ':t' => mb_substr('Copy of ' . ($src['title'] ?: 'proposal'), 0, 140), ':ty' => $src['type'], ':c' => $src['customer_name'],
        ':cn' => $src['contact_name'], ':ct' => $src['contact_title'], ':q' => $src['sell_quote_number'], ':rp' => $src['rep_prompt'],
        ':p' => $src['prefs_json'], ':cj' => $src['content_json'], ':st' => $src['content_json'] !== null ? 'ready' : 'draft',
        ':ga' => $src['generated_at'], ':now' => $now, ':n' => $user['name'], ':e' => $user['email'],
    ]);
    $newId = (int) $pdo->lastInsertId();

    $sourceMap = [];
    foreach ($pdo->query('SELECT * FROM sources WHERE proposal_id = ' . $id . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $ins = $pdo->prepare('INSERT INTO sources (proposal_id, kind, label, url, original_filename, ext, size_bytes, extracted_text, send_as_document, note, created_at, created_by_name)
            VALUES (:p, :k, :l, :u, :f, :e, :sz, :t, :d, :n, :at, :by)');
        $ins->execute([':p' => $newId, ':k' => $s['kind'], ':l' => $s['label'], ':u' => $s['url'], ':f' => $s['original_filename'], ':e' => $s['ext'],
            ':sz' => $s['size_bytes'], ':t' => $s['extracted_text'], ':d' => $s['send_as_document'], ':n' => $s['note'], ':at' => $now, ':by' => $user['name']]);
        $sid = (int) $pdo->lastInsertId();
        $sourceMap[(int) $s['id']] = $sid;
        $pdfFrom = proposals_source_dir((int) $s['id']) . '/source.pdf';
        if (is_file($pdfFrom)) {
            @mkdir(proposals_source_dir($sid), 0770, true);
            @copy($pdfFrom, proposals_source_dir($sid) . '/source.pdf');
        }
    }
    $imageMap = [];
    foreach ($pdo->query('SELECT * FROM images WHERE proposal_id = ' . $id . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $im) {
        $ins = $pdo->prepare('INSERT INTO images (proposal_id, source_id, origin, caption, ext, mime, width, height, size_bytes, source_url, created_at)
            VALUES (:p, :s, :o, :c, :e, :m, :w, :h, :b, :u, :t)');
        $ins->execute([':p' => $newId, ':s' => $im['source_id'] !== null ? ($sourceMap[(int) $im['source_id']] ?? null) : null, ':o' => $im['origin'],
            ':c' => $im['caption'], ':e' => $im['ext'], ':m' => $im['mime'], ':w' => $im['width'], ':h' => $im['height'], ':b' => $im['size_bytes'],
            ':u' => $im['source_url'], ':t' => $now]);
        $nid = (int) $pdo->lastInsertId();
        $imageMap[(int) $im['id']] = $nid;
        @copy(proposals_image_path((int) $im['id'], $im['ext']), proposals_image_path($nid, $im['ext']));
    }
    // Point the copied content at the copied pictures.
    if ($src['content_json'] !== null) {
        $c = json_decode((string) $src['content_json'], true);
        if (is_array($c)) {
            foreach ($c['product_groups'] ?? [] as $gi => $g) {
                foreach ($g['items'] ?? [] as $ii => $it) {
                    $old = $it['image_id'] ?? null;
                    $c['product_groups'][$gi]['items'][$ii]['image_id'] = $old !== null ? ($imageMap[(int) $old] ?? null) : null;
                }
            }
            foreach ($c['blocks'] ?? [] as $bi => $bl) {
                if (isset($bl['image_id'])) {
                    $c['blocks'][$bi]['image_id'] = $imageMap[(int) $bl['image_id']] ?? null;
                }
            }
            $pdo->prepare('UPDATE proposals SET content_json = :c WHERE id = :id')->execute([':c' => json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':id' => $newId]);
        }
    }
    $pdo->commit();
    proposals_respond(200, ['ok' => true] + proposals_full_payload($pdo, $newId));
}

if ($action === 'delete') {
    $id = (int) ($b['id'] ?? 0);
    proposals_require($pdo, $id);
    $pdo->prepare('UPDATE proposals SET deleted_at = :t, updated_by_name = :n WHERE id = :id')->execute([':t' => proposals_now(), ':n' => $user['name'], ':id' => $id]);
    proposals_respond(200, ['ok' => true]);
}

if ($action === 'restore_revision') {
    $id = (int) ($b['id'] ?? 0);
    $row = proposals_require($pdo, $id);
    if ($row['status'] === 'generating') {
        proposals_respond(409, ['ok' => false, 'error' => 'Wait for Clyde to finish first.']);
    }
    $stmt = $pdo->prepare('SELECT content_json FROM revisions WHERE id = :r AND proposal_id = :p');
    $stmt->execute([':r' => (int) ($b['revision_id'] ?? 0), ':p' => $id]);
    $cj = $stmt->fetchColumn();
    if ($cj === false) {
        proposals_respond(404, ['ok' => false, 'error' => 'Revision not found.']);
    }
    $pdo->prepare("UPDATE proposals SET content_json = :c, status = 'ready', job_error = NULL, version = version + 1, updated_at = :t, updated_by_name = :n WHERE id = :id")
        ->execute([':c' => $cj, ':t' => proposals_now(), ':n' => $user['name'], ':id' => $id]);
    proposals_respond(200, ['ok' => true] + proposals_full_payload($pdo, $id));
}

proposals_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

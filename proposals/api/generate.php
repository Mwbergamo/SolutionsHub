<?php
declare(strict_types=1);

/**
 * proposals/api/generate.php
 *
 * POST ?action=start  { proposal_id, instruction? }
 *   Writes the proposal (no instruction) or revises it (instruction = the
 *   rep's refine request). Answers right away with { ok, status:'generating' }
 *   and keeps running in the background -- a full proposal takes the model
 *   one to three minutes, longer than a browser request should wait. The page
 *   polls proposals.php?action=get until status is ready or error.
 *
 * Same respond-and-continue approach as relationships/api/prospecting.php.
 */

require_once __DIR__ . '/generate-core.php';

$pdo = proposals_db();
$user = proposals_require_login();
$action = $_GET['action'] ?? '';

if ($action !== 'start' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    proposals_respond(400, ['ok' => false, 'error' => 'Unknown action.']);
}

$b = proposals_read_json_body();
$id = (int) ($b['proposal_id'] ?? 0);
$proposal = proposals_require($pdo, $id);
$instruction = isset($b['instruction']) ? trim((string) $b['instruction']) : '';
$instruction = $instruction !== '' ? mb_substr($instruction, 0, 4000) : null;

if ($proposal['status'] === 'generating' && $proposal['job_started_at'] !== null
    && strtotime((string) $proposal['job_started_at']) > time() - 12 * 60) {
    proposals_respond(409, ['ok' => false, 'error' => 'Clyde is already writing this proposal. Give it a minute.']);
}
if ($instruction !== null && $proposal['content_json'] === null) {
    $instruction = null; // nothing to revise yet: write it fresh
}
$sourceCount = (int) $pdo->query('SELECT COUNT(*) FROM sources WHERE proposal_id = ' . $id)->fetchColumn();
if ($instruction === null && $sourceCount === 0 && trim((string) $proposal['rep_prompt']) === '') {
    proposals_respond(400, ['ok' => false, 'error' => 'Add at least one source (quote, document, notes or link) or some direction for Clyde first.']);
}
try {
    proposals_anthropic_config();
} catch (ProposalsGenerateError $e) {
    proposals_respond(500, ['ok' => false, 'error' => $e->getMessage()]);
}

$stmt = $pdo->prepare("UPDATE proposals SET status = 'generating', job_error = NULL, job_started_at = :t, job_instruction = :i WHERE id = :id");
$stmt->execute([':t' => proposals_now(), ':i' => $instruction, ':id' => $id]);

// ---- answer now, keep working ----
ignore_user_abort(true);
@set_time_limit(900);
$json = (string) json_encode(['ok' => true, 'status' => 'generating']);
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/json; charset=utf-8');
header('Connection: close');
header('Content-Length: ' . strlen($json));
http_response_code(200);
echo $json;
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    flush();
}

try {
    $fresh = proposals_require($pdo, $id);
    [$content, $tin, $tout] = proposals_generate($pdo, $fresh, $instruction);

    // The rep's marketing elements survive a rewrite. (Hand edits are refused while Clyde writes, so $fresh is current.)
    $before = json_decode((string) $fresh['content_json'], true);
    $content['blocks'] = is_array($before) ? ($before['blocks'] ?? []) : [];

    // Keep the title in the list in step with the proposal.
    $title = $fresh['title'] !== '' && $instruction !== null ? $fresh['title'] : ($content['title'] ?: $fresh['title']);
    $encoded = json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $pdo->beginTransaction();
    $u = $pdo->prepare("UPDATE proposals SET content_json = :c, status = 'ready', job_error = NULL, generated_at = :t, title = :title,
        tokens_in = tokens_in + :ti, tokens_out = tokens_out + :to, version = version + 1, updated_at = :t, updated_by_name = :n WHERE id = :id");
    $u->execute([':c' => $encoded, ':t' => proposals_now(), ':title' => $title, ':ti' => $tin, ':to' => $tout, ':n' => $user['name'], ':id' => $id]);
    $r = $pdo->prepare('INSERT INTO revisions (proposal_id, content_json, instruction, created_at, created_by_name) VALUES (:p, :c, :i, :t, :n)');
    $r->execute([':p' => $id, ':c' => $encoded, ':i' => $instruction ?? 'Written by Clyde', ':t' => proposals_now(), ':n' => $user['name']]);
    // Keep the 30 newest revisions per proposal.
    $pdo->exec('DELETE FROM revisions WHERE proposal_id = ' . $id . ' AND id NOT IN (SELECT id FROM revisions WHERE proposal_id = ' . $id . ' ORDER BY id DESC LIMIT 30)');
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $msg = ($e instanceof ProposalsGenerateError || $e instanceof ProposalsSourceError) ? $e->getMessage() : 'Something went wrong while writing the proposal.';
    error_log('[proposals] generate ' . $id . ' failed: ' . $e->getMessage());
    $f = $pdo->prepare("UPDATE proposals SET status = :s, job_error = :e WHERE id = :id");
    $f->execute([':s' => $proposal['content_json'] !== null ? 'ready' : 'error', ':e' => $msg, ':id' => $id]);
}

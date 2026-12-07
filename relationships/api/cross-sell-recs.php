<?php
/**
 * relationships/api/cross-sell-recs.php
 *
 * Cross-Sell Report -> Managed IT Services recommendations (added 2026-12-07). See cross-sell-recs-core.php
 * for the rules. Every action is limited to the signed-in rep's territories.
 *
 * GET  ?action=list                 -> { ok, customers: [ { customer_id, customer_name, territory, signals,
 *                                        recs: [ { key, label, type, reasons, not_fit, note, set_by_name, set_at } ],
 *                                        open_count, removed: null | { note, by, at } } ] }
 * GET  ?action=export               -> CSV download (opens in Excel), one row per customer x recommendation
 * POST ?action=set_status  { customer_id, rec_key, not_fit: bool, note? }   mark / unmark one recommendation Not a fit
 * POST ?action=remove      { customer_id, removed: bool, note? }            take a customer off / back on the list
 */

declare(strict_types=1);

require_once __DIR__ . '/cross-sell-recs-core.php';

$pdo = relationships_db();
$user = relationships_require_login($pdo);
$allowedTerritories = relationships_allowed_territories($pdo);
$action = $_GET['action'] ?? '';

if ($action === 'list') {
    relationships_respond(200, ['ok' => true, 'customers' => relationships_cross_sell_recommendations($pdo, $allowedTerritories)]);
}

if ($action === 'export') {
    $csv = relationships_cross_sell_recs_csv(relationships_cross_sell_recommendations($pdo, $allowedTerritories));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="managed-it-recommendations-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    echo $csv;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    relationships_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$data = relationships_read_json_body();
$customerId = (int) ($data['customer_id'] ?? 0);
if ($customerId <= 0) {
    relationships_respond(400, ['ok' => false, 'error' => 'Missing customer_id.']);
}
relationships_require_territory_scope($allowedTerritories, relationships_customer_territory($pdo, $customerId));
$note = mb_substr(trim((string) ($data['note'] ?? '')), 0, 500);

if ($action === 'set_status') {
    $key = (string) ($data['rec_key'] ?? '');
    if (!array_key_exists($key, relationships_cross_sell_rec_labels())) {
        relationships_respond(400, ['ok' => false, 'error' => 'Unknown recommendation.']);
    }
    $pdo->prepare('DELETE FROM cross_sell_rec_status WHERE customer_id = :c AND rec_key = :k')->execute([':c' => $customerId, ':k' => $key]);
    if (!empty($data['not_fit'])) {
        $pdo->prepare('INSERT INTO cross_sell_rec_status (customer_id, rec_key, status, note, set_by_user_id, set_by_name) VALUES (:c, :k, \'not_fit\', :n, :u, :un)')
            ->execute([':c' => $customerId, ':k' => $key, ':n' => $note !== '' ? $note : null, ':u' => $user['id'], ':un' => $user['name']]);
    }
    relationships_respond(200, ['ok' => true]);
}

if ($action === 'remove') {
    $pdo->prepare('DELETE FROM cross_sell_rec_removed WHERE customer_id = :c')->execute([':c' => $customerId]);
    if (!empty($data['removed'])) {
        $pdo->prepare('INSERT INTO cross_sell_rec_removed (customer_id, note, removed_by_user_id, removed_by_name) VALUES (:c, :n, :u, :un)')
            ->execute([':c' => $customerId, ':n' => $note !== '' ? $note : null, ':u' => $user['id'], ':un' => $user['name']]);
    }
    relationships_respond(200, ['ok' => true]);
}

relationships_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

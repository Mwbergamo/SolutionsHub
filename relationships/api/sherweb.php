<?php
/**
 * relationships/api/sherweb.php
 *
 * Microsoft 365 renewals from Sherweb (Cumulus). See sherweb-core.php for
 * the design; credentials live in sherweb-config.php (gitignored; see
 * sherweb-config.sample.php). Read-only toward Sherweb.
 *
 * GET ?action=renewals
 *   Any signed-in user. The front-page renewal board: one card per client
 *   (territory-scoped) with a Microsoft commitment term ending in the next
 *   warning_days days -> { ok, cards[], unmatched[] (admins only),
 *   unmatched_count, warning_days, last_synced_at, is_admin, configured }.
 *
 * GET ?action=customer&customer_id=N
 *   Anyone who can see customer N. Their Sherweb account(s) and every
 *   subscription with its term end / renewal status.
 *
 * GET ?action=accounts            Admin. Every Sherweb account and how it matched.
 * GET ?action=customers_lookup    Admin. id + name of every customer, for the link picker.
 * POST ?action=link {sherweb_id, customer_id: N | 0 (not a client) | null (clear)}   Admin.
 * POST ?action=sync_start         Admin. Pulls the customer list and queues the subscription fetch.
 * POST ?action=sync_step {limit}  Admin. Fetches the next batch; call until done.
 * GET ?action=test                Admin. Proves the keys work -> { ok, customers, sample[] }.
 *
 * POSTs need Content-Type: application/json (apiPost() sends it) -- a
 * cross-site HTML form cannot set that, same idea as itglue.php's
 * X-Requested-With check.
 */

declare(strict_types=1);

require_once __DIR__ . '/sherweb-core.php';

$pdo = relationships_db();
$user = relationships_require_login($pdo);
$action = (string) ($_GET['action'] ?? '');
$isAdmin = relationships_current_user_is_territory_admin($pdo);

function relationships_sherweb_require_admin(bool $isAdmin): void
{
    if (!$isAdmin) {
        relationships_respond(403, ['ok' => false, 'error' => 'Only a Relationships admin can do that.']);
    }
}

function relationships_sherweb_require_json_post(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        relationships_respond(405, ['ok' => false, 'error' => 'POST only.']);
    }
    if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) {
        relationships_respond(415, ['ok' => false, 'error' => 'Expected a JSON request.']);
    }
    return relationships_read_json_body();
}

try {
    switch ($action) {
        case 'renewals':
            $allowed = relationships_allowed_territories($pdo);
            $out = relationships_sherweb_renewals($pdo, $allowed, $isAdmin);
            relationships_respond(200, ['ok' => true, 'is_admin' => $isAdmin, 'configured' => relationships_sherweb_is_configured()] + $out);

        case 'customer':
            $customerId = (int) ($_GET['customer_id'] ?? 0);
            if ($customerId <= 0) {
                relationships_respond(400, ['ok' => false, 'error' => 'customer_id is required.']);
            }
            relationships_require_territory_scope(relationships_allowed_territories($pdo), relationships_customer_territory($pdo, $customerId));
            relationships_respond(200, ['ok' => true] + relationships_sherweb_customer_detail($pdo, $customerId));

        case 'accounts':
            relationships_sherweb_require_admin($isAdmin);
            relationships_respond(200, ['ok' => true, 'accounts' => relationships_sherweb_accounts($pdo)]);

        case 'customers_lookup':
            relationships_sherweb_require_admin($isAdmin);
            $rows = $pdo->query("SELECT id, name FROM customers WHERE COALESCE(is_duplicate_hidden, 0) = 0 AND COALESCE(cw_bucket, '') != 'excluded' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
            relationships_respond(200, ['ok' => true, 'customers' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']], $rows)]);

        case 'link':
            relationships_sherweb_require_admin($isAdmin);
            $body = relationships_sherweb_require_json_post();
            $sid = trim((string) ($body['sherweb_id'] ?? ''));
            if ($sid === '') {
                relationships_respond(400, ['ok' => false, 'error' => 'sherweb_id is required.']);
            }
            $cid = array_key_exists('customer_id', $body) && $body['customer_id'] !== null ? (int) $body['customer_id'] : null;
            relationships_sherweb_set_link($pdo, $sid, $cid, (string) ($user['name'] ?? $user['email'] ?? ''));
            relationships_respond(200, ['ok' => true]);

        case 'sync_start':
            relationships_sherweb_require_admin($isAdmin);
            relationships_sherweb_require_json_post();
            @set_time_limit(120);
            relationships_respond(200, ['ok' => true] + relationships_sherweb_sync_start($pdo));

        case 'sync_step':
            relationships_sherweb_require_admin($isAdmin);
            $body = relationships_sherweb_require_json_post();
            @set_time_limit(120);
            // 20 per call at ~0.7s each keeps one request well under typical shared-hosting time limits.
            $r = relationships_sherweb_sync_step($pdo, (int) ($body['limit'] ?? 20));
            relationships_respond(200, ['ok' => $r['fatal'] === null, 'error' => $r['fatal']] + $r);

        case 'test':
            relationships_sherweb_require_admin($isAdmin);
            $resp = relationships_sherweb_get('/service-provider/v1/customers');
            $items = (array) ($resp['items'] ?? []);
            relationships_respond(200, ['ok' => true, 'customers' => count($items), 'sample' => array_slice(array_map(static fn ($c) => (string) ($c['displayName'] ?? ''), $items), 0, 5)]);

        default:
            relationships_respond(400, ['ok' => false, 'error' => 'Unknown action.']);
    }
} catch (RelationshipsSherwebError $e) {
    relationships_respond(502, ['ok' => false, 'error' => $e->getMessage()]);
}

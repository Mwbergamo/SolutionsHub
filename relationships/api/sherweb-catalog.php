<?php
/**
 * relationships/api/sherweb-catalog.php
 *
 * Provided Licenses (Solutions Hub > IT Services) -- added 2026-12-07. See sherweb-catalog-core.php.
 *
 * GET  ?action=list    any signed-in user: { ok, items: [...], unpriced, synced_at, error, configured, can_sync }
 * POST ?action=sync    admin: re-reads the catalog and prices from Sherweb now -> { ok, items, priced }
 * GET  ?action=probe   admin: a raw sample of what Sherweb returns (first 3 catalog objects and their
 *                      pricing) -- for checking field names, since Sherweb doesn't document the catalog shape.
 */

declare(strict_types=1);

require_once __DIR__ . '/sherweb-catalog-core.php';

$pdo = relationships_db();
$user = relationships_require_login($pdo);
$isAdmin = relationships_current_user_is_territory_admin($pdo);
$action = $_GET['action'] ?? '';

if ($action === 'list') {
    relationships_respond(200, ['ok' => true, 'can_sync' => $isAdmin] + relationships_sherweb_catalog_list($pdo));
}

if (!$isAdmin) {
    relationships_respond(403, ['ok' => false, 'error' => 'Only an administrator can do that.']);
}

if ($action === 'sync') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        relationships_respond(405, ['ok' => false, 'error' => 'POST required.']);
    }
    // The live catalog is several thousand SKUs: 1 catalog call + 1 pricing call per 100, paced ~0.7s apart.
    @set_time_limit(0);
    @ignore_user_abort(true);
    try {
        $r = relationships_sherweb_catalog_sync($pdo);
    } catch (RelationshipsSherwebError $e) {
        relationships_respond(502, ['ok' => false, 'error' => $e->getMessage()]);
    }
    relationships_respond(200, ['ok' => true] + $r);
}

if ($action === 'probe') {
    try {
        $customerId = relationships_sherweb_catalog_customer($pdo);
        $resp = relationships_sherweb_get('/service-provider/v1/customer-catalogs/' . rawurlencode($customerId));
        $items = array_slice(array_values(relationships_sherweb_catalog_extract($resp)), 0, 3);
        $prices = $items ? relationships_sherweb_catalog_prices($customerId, array_column($items, 'sku')) : [];
    } catch (RelationshipsSherwebError $e) {
        relationships_respond(502, ['ok' => false, 'error' => $e->getMessage()]);
    }
    relationships_respond(200, [
        'ok' => true, 'customer_id' => $customerId,
        'top_level_keys' => is_array($resp) ? array_keys($resp) : [],
        'sample' => $items, 'pricing' => $prices,
    ]);
}

relationships_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

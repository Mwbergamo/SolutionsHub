<?php
// CLI-only: php relationships/api/tests/sherweb-catalog-test.php
//
// Covers the 2026-12-07 Provided Licenses catalog (sherweb-catalog-core.php) against a fake Sherweb
// API (no network) and an in-memory database: catalog-customer choice, the tolerant catalog parser
// (flat and product -> skus shapes), Microsoft-only filtering, batched pricing POSTs, per-unit
// monthly / yearly / one-time prices, and keeping the last good catalog when a sync fails.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../sherweb-catalog-core.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
    else echo "ok   $label\n";
}

$GLOBALS['relationships_sherweb_config_override'] = ['client_id' => 'cid', 'client_secret' => 'sec', 'subscription_key' => 'subkey'];
$GLOBALS['relationships_sherweb_token_cache'] = tempnam(sys_get_temp_dir(), 'swtok');
@unlink($GLOBALS['relationships_sherweb_token_cache']);

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
relationships_migrate($pdo);
$pdo->exec("INSERT INTO sherweb_customers (sherweb_id, display_name, suspended_on) VALUES ('sw-old', 'Aaa Old', '2026-01-01'), ('sw-ref', 'Bbb Reference', NULL)");

// A product -> skus shape, mixed vendors, plus 120 Microsoft SKUs to force 3 pricing batches.
$catalog = ['items' => [
    ['name' => 'Microsoft 365 Business Premium', 'vendorName' => 'Microsoft', 'category' => 'Productivity',
     'skus' => [
        ['sku' => 'MS-BP-M', 'commitmentTerm' => ['type' => 'Monthly'], 'description' => 'Monthly commitment'],
        ['sku' => 'MS-BP-A', 'commitmentTerm' => ['type' => 'Annual'], 'cost' => 18.5],
     ]],
    ['productName' => 'Acronis Cyber Protect', 'vendorName' => 'Acronis', 'sku' => 'ACR-1'],
    ['productName' => 'Exchange Online (Plan 1)', 'sku' => 'MS-EXO'],                  // no vendor: name says Microsoft
    ['productName' => 'Teams Phone Standard', 'sku' => 'MS-NOPRICE', 'vendorName' => 'Microsoft Corporation'],
]];
for ($i = 0; $i < 120; $i++) {
    $catalog['items'][] = ['productName' => 'Microsoft Thing ' . $i, 'vendorName' => 'Microsoft', 'sku' => 'MS-BULK-' . $i];
}
$priceFor = [
    'MS-BP-M' => ['recurringFee' => 26.4, 'setupFee' => 0, 'currency' => 'Usd', 'billingCycle' => 'monthly'],
    'MS-BP-A' => ['recurringFee' => 264.0, 'setupFee' => 0, 'currency' => 'Usd', 'billingCycle' => 'yearly'],
    'MS-EXO' => ['recurringFee' => 4.8, 'setupFee' => 1.5, 'currency' => 'Usd', 'billingCycle' => 'monthly'],
];
$calls = [];
$catalogStatus = 200;
$GLOBALS['relationships_sherweb_transport'] = function (string $method, string $url, array $headers, ?string $body) use (&$calls, &$catalog, $priceFor, &$catalogStatus): array {
    $calls[] = [$method, $url, $body];
    if (str_ends_with($url, '/auth/oidc/connect/token')) {
        return [200, json_encode(['access_token' => 'tok-1', 'expires_in' => 3600])];
    }
    if (preg_match('#/customer-catalogs/([^/]+)/catalog-items-pricing$#', $url, $m)) {
        if ($method !== 'POST' || !in_array('Content-Type: application/json', $headers, true)) return [415, '{}'];
        $skus = json_decode((string) $body, true)['skus'] ?? [];
        if (!empty($GLOBALS['reject_big_batches']) && count($skus) > 30) return [400, json_encode(['title' => 'too many skus'])];
        $out = [];
        foreach ($skus as $s) {
            $p = $priceFor[$s] ?? (str_starts_with($s, 'MS-BULK-') ? ['recurringFee' => 1.0, 'setupFee' => 0, 'currency' => 'Usd', 'billingCycle' => 'monthly'] : null);
            if ($p) $out[] = ['sku' => $s, 'pricingInformation' => $p];
        }
        return [200, json_encode(['customerId' => urldecode($m[1]), 'catalogItems' => $out])];
    }
    if (preg_match('#/customer-catalogs/([^/?]+)$#', $url, $m)) {
        return [$catalogStatus, json_encode($catalogStatus === 200 ? $catalog : ['title' => 'down'])];
    }
    return [404, '{}'];
};

// ---------------------------------------------------------------- helpers
check('unit prices: monthly', relationships_sherweb_catalog_unit_prices(10.0, 'monthly'), ['per_month' => 10.0, 'per_year' => 120.0, 'one_time' => null]);
check('unit prices: yearly', relationships_sherweb_catalog_unit_prices(264.0, 'yearly'), ['per_month' => 22.0, 'per_year' => 264.0, 'one_time' => null]);
check('unit prices: triennial upfront', relationships_sherweb_catalog_unit_prices(5400.0, 'triennial'), ['per_month' => 150.0, 'per_year' => 1800.0, 'one_time' => null]);
check('unit prices: annual', relationships_sherweb_catalog_unit_prices(120.0, 'annual'), ['per_month' => 10.0, 'per_year' => 120.0, 'one_time' => null]);
check('unit prices: once', relationships_sherweb_catalog_unit_prices(15.0, 'once'), ['per_month' => null, 'per_year' => null, 'one_time' => 15.0]);
check('catalog customer: first non-suspended', relationships_sherweb_catalog_customer($pdo), 'sw-ref');
$GLOBALS['relationships_sherweb_config_override']['catalog_customer_id'] = 'sw-config';
check('catalog customer: config wins', relationships_sherweb_catalog_customer($pdo), 'sw-config');

$ex = relationships_sherweb_catalog_extract($catalog);
check('extract: sku under product inherits name/vendor', [$ex['MS-BP-A']['name'], $ex['MS-BP-A']['vendor'], $ex['MS-BP-A']['term'], $ex['MS-BP-A']['cost']], ['Microsoft 365 Business Premium', 'Microsoft', 'Annual', 18.5]);
check('extract: flat item', [$ex['ACR-1']['name'], $ex['ACR-1']['vendor']], ['Acronis Cyber Protect', 'Acronis']);


// ---------------------------------------------------------------- live shape (seen 2026-12-07)
$liveItem = ['sku' => 'SW-P-O365-650-T1T', 'name' => [['culture' => 'fr', 'value' => 'Dragon FR'], ['culture' => 'en', 'value' => 'Dragon Copilot (Physician Per User) (Education Student Pricing) (NCE) - Triennial']],
    'description' => [['culture' => 'en', 'value' => 'Clinical documentation app.']], 'billingCycle' => 'triennial', 'commitmentTerm' => 'triennial'];
$lx = relationships_sherweb_catalog_extract(['customerId' => 'x', 'catalogItems' => [$liveItem]]);
check('live: localized name/description in English', [$lx['SW-P-O365-650-T1T']['name'], $lx['SW-P-O365-650-T1T']['description'], $lx['SW-P-O365-650-T1T']['term']],
    ['Dragon Copilot (Physician Per User) (Education Student Pricing) (NCE) - Triennial', 'Clinical documentation app.', 'triennial']);
check('live: no vendor, NCE -> Microsoft', relationships_sherweb_catalog_item_is_microsoft($lx['SW-P-O365-650-T1T']), true);
check('segment: education', relationships_sherweb_segment('X (Education Student Pricing) (NCE)'), 'Education');
check('segment: non-profit', relationships_sherweb_segment('X (Non-Profit Pricing) (NCE)'), 'Non-profit');
check('segment: commercial', relationships_sherweb_segment('Microsoft 365 Business Premium (NCE) - Annual'), 'Commercial');

// ---------------------------------------------------------------- sync
$r = relationships_sherweb_catalog_sync($pdo);
check('sync: Microsoft only, Acronis dropped', $r, ['items' => 124, 'priced' => 123]);
$priceCalls = array_values(array_filter($calls, fn ($c) => str_contains($c[1], 'catalog-items-pricing')));
check('sync: pricing in batches of 100', count($priceCalls), 2);
check('sync: read the configured customer', str_contains($priceCalls[0][1], '/customer-catalogs/sw-config/'), true);
check('sync: Acronis not stored', (int) $pdo->query("SELECT COUNT(*) FROM sherweb_catalog_items WHERE sku = 'ACR-1'")->fetchColumn(), 0);

$list = relationships_sherweb_catalog_list($pdo);
$by = array_column($list['items'], null, 'sku');
check('list: unpriced SKU hidden and counted', [isset($by['MS-NOPRICE']), $list['unpriced']], [false, 1]);
check('list: annual-billed price', [$by['MS-BP-A']['per_month'], $by['MS-BP-A']['per_year'], $by['MS-BP-A']['cost'], $by['MS-BP-A']['term'], $by['MS-BP-A']['segment']], [22.0, 264.0, 18.5, 'annual', 'Commercial']);
check('list: monthly price + setup', [$by['MS-EXO']['per_month'], $by['MS-EXO']['per_year'], $by['MS-EXO']['setup_fee'], $by['MS-EXO']['cost']], [4.8, 57.6, 1.5, null]);
check('list: synced, no error', [$list['synced_at'] !== null, $list['error']], [true, null]);

// ---------------------------------------------------------------- failure keeps last good catalog
$catalogStatus = 500;
try { relationships_sherweb_catalog_sync($pdo); $threw = false; } catch (RelationshipsSherwebError $e) { $threw = true; }
$list = relationships_sherweb_catalog_list($pdo);
check('failed sync: throws, keeps items, records error', [$threw, count($list['items']), str_contains((string) $list['error'], '500')], [true, 123, true]);
$catalogStatus = 200;
relationships_sherweb_catalog_sync($pdo);
check('next good sync clears the error', relationships_sherweb_catalog_list($pdo)['error'], null);

// ---------------------------------------------------------------- Sherweb rejects big batches: split and retry
$GLOBALS['reject_big_batches'] = true;
check('rejected batches are split, nothing lost', relationships_sherweb_catalog_sync($pdo), ['items' => 124, 'priced' => 123]);
$GLOBALS['reject_big_batches'] = false;

// ---------------------------------------------------------------- every vendor when microsoft_only is off
$GLOBALS['relationships_sherweb_config_override']['microsoft_only'] = false;
check('microsoft_only false keeps Acronis', relationships_sherweb_catalog_sync($pdo)['items'], 125);

// ---------------------------------------------------------------- favorites, per rep
$pdo->exec("INSERT INTO crc_users (id, name, email, password_hash) VALUES (901, 'Rep A', 'a@x.com', 'x'), (902, 'Rep B', 'b@x.com', 'x')");
relationships_sherweb_license_favorite_set($pdo, 901, 'MS-EXO', true);
relationships_sherweb_license_favorite_set($pdo, 901, 'BITTITAN-MIGRATION', true);
relationships_sherweb_license_favorite_set($pdo, 901, 'MS-EXO', true); // twice is fine
relationships_sherweb_license_favorite_set($pdo, 902, 'MS-BP-A', true);
check('favorites: per rep, no duplicates', [count(relationships_sherweb_license_favorites($pdo, 901)), relationships_sherweb_license_favorites($pdo, 902)], [2, ['MS-BP-A']]);
relationships_sherweb_license_favorite_set($pdo, 901, 'MS-EXO', false);
check('favorites: unstar', relationships_sherweb_license_favorites($pdo, 901), ['BITTITAN-MIGRATION']);
relationships_sherweb_catalog_sync($pdo);
check('favorites survive a sync', relationships_sherweb_license_favorites($pdo, 902), ['MS-BP-A']);

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit($fails ? 1 : 0);

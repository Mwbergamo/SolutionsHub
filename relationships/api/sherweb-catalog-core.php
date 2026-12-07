<?php
/**
 * relationships/api/sherweb-catalog-core.php
 *
 * Provided Licenses -- added 2026-12-07 per Michael: "poll all of the products within Sherweb and
 * add them as items available for quoting within the solutions hub ... a searchable list of
 * products, showing their current cost/price per unit, per month, per year".
 *
 * Decisions (Michael, 2026-12-07):
 *   - Price: quote Sherweb's price as-is (the price list in Cumulus). No markup is applied here.
 *     A cost is shown only if Sherweb's catalog itself carries one.
 *   - Products: Microsoft only (same microsoft_only setting as the renewal cards).
 *   - Quoting: Solution Summary only (no ConnectWise Sell line items).
 *
 * Sherweb only publishes a catalog PER CUSTOMER, so the sync reads one "catalog customer"
 * (sherweb-config.php 'catalog_customer_id', else the first active Sherweb customer):
 *   GET  /service-provider/v1/customer-catalogs/{customerId}                       (beta)
 *   POST /service-provider/v1/customer-catalogs/{customerId}/catalog-items-pricing (beta)
 *        body { skus: [...] } -> { customerId, catalogItems: [ { sku, pricingInformation:
 *        { recurringFee, setupFee, currency, billingCycle ('monthly'|'yearly'|'once') } } ] }
 * Both are read-only. GetCustomerCatalog's response shape isn't documented by Sherweb (as of
 * 2026-12-07), so relationships_sherweb_catalog_extract() walks the JSON for every object carrying
 * a "sku" and reads names/vendor/term from the usual field names, falling back to the parent
 * object's. Admins can see a raw sample with sherweb-catalog.php?action=probe.
 *
 * Sync = 1 catalog call + 1 pricing call per 50 SKUs, paced like the renewal sync. Run nightly
 * from sherweb-cron.php, or on demand by an admin from the Provided Licenses screen.
 */

declare(strict_types=1);

require_once __DIR__ . '/sherweb-core.php';

const RELATIONSHIPS_SHERWEB_PRICING_BATCH = 50;

function relationships_sherweb_catalog_customer(PDO $pdo): string
{
    $cfg = relationships_sherweb_config();
    if ($cfg['catalog_customer_id'] !== '') {
        return $cfg['catalog_customer_id'];
    }
    $id = $pdo->query("SELECT sherweb_id FROM sherweb_customers WHERE COALESCE(suspended_on, '') = '' ORDER BY display_name LIMIT 1")->fetchColumn();
    if ($id === false || $id === null || $id === '') {
        // Renewal sync hasn't run yet -- ask Sherweb directly.
        $resp = relationships_sherweb_get('/service-provider/v1/customers');
        foreach ((array) ($resp['items'] ?? []) as $c) {
            if (is_array($c) && !empty($c['id']) && empty($c['suspendedOn'])) {
                return (string) $c['id'];
            }
        }
        throw new RelationshipsSherwebError('No Sherweb customer to read the catalog from. Set catalog_customer_id in sherweb-config.php.');
    }
    return (string) $id;
}

/** First non-empty scalar among $keys in $a. Objects like { type: 'Annual' } / { amount: 9.5 } are unwrapped. */
function relationships_sherweb_pick(array $a, array $keys)
{
    foreach ($keys as $k) {
        if (!array_key_exists($k, $a)) {
            continue;
        }
        $v = $a[$k];
        if (is_array($v)) {
            foreach (['type', 'name', 'value', 'amount', 'displayName'] as $inner) {
                if (isset($v[$inner]) && is_scalar($v[$inner]) && (string) $v[$inner] !== '') {
                    return $v[$inner];
                }
            }
            continue;
        }
        if ($v !== null && $v !== '' && is_scalar($v)) {
            return $v;
        }
    }
    return null;
}

/**
 * Every object in the GetCustomerCatalog response that carries a "sku", normalised. $ctx holds
 * the nearest ancestor's name/vendor/category so a { product: { name, skus: [ { sku } ] } } shape
 * still gets a product name.
 */
function relationships_sherweb_catalog_extract($node, array $ctx = [], array &$out = []): array
{
    if (!is_array($node)) {
        return $out;
    }
    $isList = array_is_list($node);
    if (!$isList) {
        $name = relationships_sherweb_pick($node, ['name', 'productName', 'displayName', 'title', 'skuName', 'offerName']);
        $vendor = relationships_sherweb_pick($node, ['vendorName', 'vendor', 'publisherName', 'publisher', 'manufacturer', 'manufacturerName']);
        if ($vendor === null && isset($node['skuComposition'][0]) && is_array($node['skuComposition'][0])) {
            $vendor = relationships_sherweb_pick($node['skuComposition'][0], ['vendorName', 'vendor']);
        }
        $category = relationships_sherweb_pick($node, ['category', 'categoryName', 'platformName', 'platform', 'productType', 'serviceName']);
        $here = [
            'name' => $name !== null ? (string) $name : ($ctx['name'] ?? ''),
            'vendor' => $vendor !== null ? (string) $vendor : ($ctx['vendor'] ?? ''),
            'category' => $category !== null ? (string) $category : ($ctx['category'] ?? ''),
        ];
        $sku = $node['sku'] ?? null;
        if (is_string($sku) && trim($sku) !== '') {
            $desc = relationships_sherweb_pick($node, ['description', 'shortDescription', 'longDescription']);
            $cost = relationships_sherweb_pick($node, ['cost', 'unitCost', 'partnerCost', 'purchasePrice', 'costPrice', 'buyPrice']);
            $out[trim($sku)] = [
                'sku' => trim($sku),
                'name' => $here['name'] !== '' ? $here['name'] : ($desc !== null ? mb_substr((string) $desc, 0, 200) : trim($sku)),
                'description' => $desc !== null ? (string) $desc : '',
                'vendor' => $here['vendor'],
                'category' => $here['category'],
                'term' => (string) (relationships_sherweb_pick($node, ['commitmentTerm', 'commitmentTermType', 'termType', 'term', 'termDuration', 'commitment']) ?? ''),
                'billing_cycle' => strtolower((string) (relationships_sherweb_pick($node, ['billingCycle', 'billingFrequency', 'billingPeriod']) ?? '')),
                'cost' => is_numeric($cost) ? (float) $cost : null,
                'raw' => $node,
            ];
        }
        $ctx = $here;
    }
    foreach ($node as $k => $child) {
        if (is_array($child) && $k !== 'skuComposition') {
            relationships_sherweb_catalog_extract($child, $ctx, $out);
        }
    }
    return $out;
}

function relationships_sherweb_catalog_item_is_microsoft(array $it): bool
{
    if (stripos($it['vendor'], 'microsoft') !== false) {
        return true;
    }
    if ($it['vendor'] !== '' ) {
        return false; // a named non-Microsoft vendor (Acronis, Keeper, ...)
    }
    return relationships_sherweb_is_microsoft(['productName' => $it['name'], 'description' => $it['description'] . ' ' . $it['category']]);
}

/** POSTs the pricing call in batches. Returns sku => PricingInformationDto. */
function relationships_sherweb_catalog_prices(string $customerId, array $skus): array
{
    $prices = [];
    foreach (array_chunk(array_values($skus), RELATIONSHIPS_SHERWEB_PRICING_BATCH) as $batch) {
        $resp = relationships_sherweb_request('POST', '/service-provider/v1/customer-catalogs/' . rawurlencode($customerId) . '/catalog-items-pricing', [], ['skus' => $batch]);
        foreach ((array) ($resp['catalogItems'] ?? $resp['items'] ?? []) as $row) {
            if (is_array($row) && isset($row['sku']) && is_array($row['pricingInformation'] ?? null)) {
                $prices[(string) $row['sku']] = $row['pricingInformation'];
            }
        }
    }
    return $prices;
}

/**
 * Full sync. Replaces sherweb_catalog_items only when Sherweb answered -- a failed sync leaves the
 * last good catalog in place and records the error. Returns ['items' => n, 'priced' => n].
 */
function relationships_sherweb_catalog_sync(PDO $pdo): array
{
    try {
        $customerId = relationships_sherweb_catalog_customer($pdo);
        $resp = relationships_sherweb_get('/service-provider/v1/customer-catalogs/' . rawurlencode($customerId));
        $items = relationships_sherweb_catalog_extract($resp);
        if (!$items) {
            throw new RelationshipsSherwebError('Sherweb returned a catalog with no products for customer ' . $customerId . '.');
        }
        $msOnly = relationships_sherweb_config()['microsoft_only'];
        foreach ($items as $sku => $it) {
            $items[$sku]['is_microsoft'] = relationships_sherweb_catalog_item_is_microsoft($it);
            if ($msOnly && !$items[$sku]['is_microsoft']) {
                unset($items[$sku]);
            }
        }
        $prices = $items ? relationships_sherweb_catalog_prices($customerId, array_keys($items)) : [];
    } catch (RelationshipsSherwebError $e) {
        relationships_sherweb_meta_set($pdo, 'sherweb_catalog_error', $e->getMessage());
        throw $e;
    }

    $now = gmdate('Y-m-d H:i:s');
    $priced = 0;
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM sherweb_catalog_items');
        $ins = $pdo->prepare(
            'INSERT INTO sherweb_catalog_items (sku, name, description, vendor, category, term, billing_cycle, recurring_fee, setup_fee,
                currency, cost, is_microsoft, priced, raw_json, synced_at)
             VALUES (:sku, :n, :d, :v, :c, :t, :bc, :rf, :sf, :cur, :cost, :ms, :p, :raw, :at)'
        );
        foreach ($items as $sku => $it) {
            $p = $prices[$sku] ?? null;
            $isPriced = is_array($p) && is_numeric($p['recurringFee'] ?? null);
            $priced += $isPriced ? 1 : 0;
            $ins->execute([
                ':sku' => $sku, ':n' => mb_substr($it['name'], 0, 300), ':d' => mb_substr($it['description'], 0, 2000),
                ':v' => $it['vendor'], ':c' => $it['category'], ':t' => $it['term'],
                ':bc' => $isPriced ? strtolower((string) ($p['billingCycle'] ?? '')) : $it['billing_cycle'],
                ':rf' => $isPriced ? (float) $p['recurringFee'] : null,
                ':sf' => $isPriced && is_numeric($p['setupFee'] ?? null) ? (float) $p['setupFee'] : null,
                ':cur' => $isPriced ? strtoupper((string) ($p['currency'] ?? '')) : '',
                ':cost' => $it['cost'], ':ms' => $it['is_microsoft'] ? 1 : 0, ':p' => $isPriced ? 1 : 0,
                ':raw' => json_encode($it['raw'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':at' => $now,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    relationships_sherweb_meta_set($pdo, 'sherweb_catalog_synced_at', $now);
    relationships_sherweb_meta_set($pdo, 'sherweb_catalog_customer', $customerId);
    relationships_sherweb_meta_set($pdo, 'sherweb_catalog_error', null);
    return ['items' => count($items), 'priced' => $priced];
}

/** Per-unit prices for display: per month, per year, one-time. Null where it doesn't apply. */
function relationships_sherweb_catalog_unit_prices(?float $fee, string $cycle): array
{
    if ($fee === null) {
        return ['per_month' => null, 'per_year' => null, 'one_time' => null];
    }
    switch ($cycle) {
        case 'monthly':
            return ['per_month' => round($fee, 4), 'per_year' => round($fee * 12, 2), 'one_time' => null];
        case 'yearly':
        case 'annual':
        case 'annually':
            return ['per_month' => round($fee / 12, 4), 'per_year' => round($fee, 2), 'one_time' => null];
        case 'once':
        case 'onetime':
        case 'one-time':
            return ['per_month' => null, 'per_year' => null, 'one_time' => round($fee, 2)];
        default:
            return ['per_month' => null, 'per_year' => null, 'one_time' => null];
    }
}

/** What the Hub's Provided Licenses screen loads. */
function relationships_sherweb_catalog_list(PDO $pdo): array
{
    $rows = $pdo->query('SELECT sku, name, description, vendor, category, term, billing_cycle, recurring_fee, setup_fee, currency, cost
        FROM sherweb_catalog_items WHERE priced = 1 ORDER BY name, term, billing_cycle')->fetchAll(PDO::FETCH_ASSOC);
    $items = array_map(static function (array $r): array {
        $fee = $r['recurring_fee'] === null ? null : (float) $r['recurring_fee'];
        return array_merge([
            'sku' => $r['sku'], 'name' => $r['name'], 'description' => mb_substr((string) $r['description'], 0, 400),
            'vendor' => $r['vendor'], 'category' => $r['category'], 'term' => $r['term'],
            'billing_cycle' => $r['billing_cycle'], 'fee' => $fee,
            'setup_fee' => $r['setup_fee'] === null ? 0.0 : (float) $r['setup_fee'],
            'currency' => $r['currency'], 'cost' => $r['cost'] === null ? null : (float) $r['cost'],
        ], relationships_sherweb_catalog_unit_prices($fee, (string) $r['billing_cycle']));
    }, $rows);
    $unpriced = (int) $pdo->query('SELECT COUNT(*) FROM sherweb_catalog_items WHERE priced = 0')->fetchColumn();
    return [
        'items' => $items,
        'unpriced' => $unpriced,
        'synced_at' => relationships_sherweb_meta_get($pdo, 'sherweb_catalog_synced_at'),
        'error' => relationships_sherweb_meta_get($pdo, 'sherweb_catalog_error'),
        'configured' => relationships_sherweb_is_configured(),
    ];
}

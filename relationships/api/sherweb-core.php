<?php
/**
 * relationships/api/sherweb-core.php
 *
 * Sherweb (Cumulus) -> Relationships: Microsoft 365 license renewals.
 * Added 2026-12-04 per Michael: "pull renewal dates and renewal date
 * warnings for Microsoft products within each customer tenant ... create a
 * card for each matched client to tell coordinators when a client is 30
 * days from a license renewing. That will trigger a meeting to discuss
 * their needs with the customer."
 *
 * Shape of the feature
 *   1. Sync (cron nightly, or an admin's "Sync now"): GetCustomers, then
 *      GetCustomerSubscriptionsDetails for each customer, stored in
 *      sherweb_customers / sherweb_subscriptions (db.php). Read-only --
 *      nothing here writes to Sherweb.
 *   2. Match: each Sherweb customer is tied to a Relationships customer --
 *      a manual link (sherweb_customer_links, set by an admin) wins,
 *      otherwise exact normalised name, otherwise a unique "one name
 *      contains the other". Same normalisation rule as the IT Glue and
 *      Automate matches. Sherweb's API carries no ConnectWise company id,
 *      so name is all there is to go on; unmatched accounts are listed for
 *      admins so a renewal never silently falls through.
 *   3. Renewal cards: a subscription whose commitment term ends within
 *      warning_days (30) raises a card for that client on the front page.
 *      The card reads "Needs meeting" until any (non-cancelled) meeting is
 *      logged for that client inside the renewal window, then "Meeting set".
 *      No separate dismiss state to keep in sync -- logging the meeting IS
 *      the acknowledgement.
 *
 * Sherweb API facts this relies on (developers.sherweb.com, read 2026-12-04)
 *   - Token: POST https://api.sherweb.com/auth/oidc/connect/token, form
 *     client_id / client_secret / scope=service-provider /
 *     grant_type=client_credentials -> bearer token.
 *   - Every call also needs header Ocp-Apim-Subscription-Key.
 *   - GET /service-provider/v1/customers -> { items: [ { id, displayName,
 *     path[], suspendedOn, customerCompanyInformation{...} } ] }
 *   - GET /service-provider/v1/billing/subscriptions/details?customerId=
 *     -> { items: [ { id, productName, description, sku, quantity,
 *     purchaseDate, estStatus, commitmentTerm: null | { type
 *     (Monthly|Annual|Biennial|Triennial), termEndDate (last day of the
 *     term), renewalConfiguration: null (will NOT auto-renew) | {
 *     renewalDate (first day of next term), scheduledQuantity,
 *     renewToExtendedServiceTerm } }, skuComposition: [ { vendorName, ...
 *     } ] } ] }. (The older /billing/subscriptions endpoint is deprecated.)
 *   - Limits: 3 concurrent, 100/minute, 10,000/day -> requests are paced
 *     at least RELATIONSHIPS_SHERWEB_MIN_GAP_MS apart.
 */

declare(strict_types=1);

require_once __DIR__ . '/_util.php';
require_once __DIR__ . '/territory-access.php';

class RelationshipsSherwebError extends RuntimeException
{
    /** True for errors that will fail every following call too (bad keys, rate limit) -- the sync stops instead of burning through the queue. */
    public bool $fatal = false;
}

const RELATIONSHIPS_SHERWEB_MIN_GAP_MS = 700; // ~85 requests/minute, under Sherweb's 100

/* ------------------------------------------------------------------ config */

function relationships_sherweb_config_path(): string
{
    return __DIR__ . '/sherweb-config.php';
}

function relationships_sherweb_is_configured(): bool
{
    try {
        relationships_sherweb_config();
        return true;
    } catch (RelationshipsSherwebError $e) {
        return false;
    }
}

function relationships_sherweb_config(): array
{
    static $config = null;
    if (isset($GLOBALS['relationships_sherweb_config_override'])) { // tests
        $config = null;
        $raw = $GLOBALS['relationships_sherweb_config_override'];
    } elseif ($config !== null) {
        return $config;
    } else {
        $path = relationships_sherweb_config_path();
        if (!is_file($path)) {
            throw new RelationshipsSherwebError('sherweb-config.php is missing. Copy sherweb-config.sample.php to sherweb-config.php in relationships/api and fill in the Sherweb API keys.');
        }
        $raw = require $path;
    }
    if (!is_array($raw)) {
        throw new RelationshipsSherwebError('sherweb-config.php must return an array.');
    }
    foreach (['client_id', 'client_secret', 'subscription_key'] as $key) {
        if (empty($raw[$key]) || $raw[$key] === 'REPLACE_ME') {
            throw new RelationshipsSherwebError("sherweb-config.php is missing a real value for \"$key\".");
        }
    }
    $cfg = [
        'client_id' => (string) $raw['client_id'],
        'client_secret' => (string) $raw['client_secret'],
        'subscription_key' => (string) $raw['subscription_key'],
        'base_url' => rtrim((string) ($raw['base_url'] ?? 'https://api.sherweb.com'), '/'),
        'warning_days' => max(1, min(180, (int) ($raw['warning_days'] ?? 30))),
        'alert_term_types' => array_values(array_map('strval', (array) ($raw['alert_term_types'] ?? ['Annual', 'Biennial', 'Triennial']))),
        'microsoft_only' => (bool) ($raw['microsoft_only'] ?? true),
        // Provided Licenses catalog (sherweb-catalog-core.php): the Sherweb customer whose catalog and
        // price list the Hub quotes from. '' = use the first active Sherweb customer.
        'catalog_customer_id' => trim((string) ($raw['catalog_customer_id'] ?? '')),
    ];
    if (!isset($GLOBALS['relationships_sherweb_config_override'])) {
        $config = $cfg;
    }
    return $cfg;
}

/**
 * Renewal-card settings, readable even before the API keys are filled in
 * (the dashboard still needs warning_days to label the gauge).
 */
function relationships_sherweb_settings(): array
{
    try {
        $c = relationships_sherweb_config();
    } catch (RelationshipsSherwebError $e) {
        $c = ['warning_days' => 30, 'alert_term_types' => ['Annual', 'Biennial', 'Triennial'], 'microsoft_only' => true];
    }
    return ['warning_days' => $c['warning_days'], 'alert_term_types' => $c['alert_term_types'], 'microsoft_only' => $c['microsoft_only']];
}

/* ------------------------------------------------------------------ HTTP */

/**
 * One HTTP request. Returns [status, body string]. Tests swap the network
 * out by setting $GLOBALS['relationships_sherweb_transport'] to a callable
 * with this same signature.
 */
function relationships_sherweb_http(string $method, string $url, array $headers, ?string $body = null): array
{
    if (isset($GLOBALS['relationships_sherweb_transport'])) {
        return ($GLOBALS['relationships_sherweb_transport'])($method, $url, $headers, $body);
    }
    relationships_sherweb_pace();
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => $method,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        throw new RelationshipsSherwebError('Could not reach Sherweb: ' . $err);
    }
    return [$status, (string) $resp];
}

/** Keeps successive requests at least RELATIONSHIPS_SHERWEB_MIN_GAP_MS apart (100/minute limit). */
function relationships_sherweb_pace(): void
{
    static $last = 0.0;
    $now = microtime(true);
    $wait = ($last + RELATIONSHIPS_SHERWEB_MIN_GAP_MS / 1000) - $now;
    if ($wait > 0) {
        usleep((int) ($wait * 1_000_000));
    }
    $last = microtime(true);
}

function relationships_sherweb_token_cache_path(): string
{
    return $GLOBALS['relationships_sherweb_token_cache'] ?? (__DIR__ . '/../data/sherweb-token.json');
}

/** Bearer token, cached on disk until a minute before it expires. */
function relationships_sherweb_token(bool $forceNew = false): string
{
    $cache = relationships_sherweb_token_cache_path();
    if (!$forceNew && is_file($cache)) {
        $c = json_decode((string) @file_get_contents($cache), true);
        if (is_array($c) && !empty($c['access_token']) && (int) ($c['expires_at'] ?? 0) > time() + 60) {
            return (string) $c['access_token'];
        }
    }
    $cfg = relationships_sherweb_config();
    [$status, $body] = relationships_sherweb_http('POST', $cfg['base_url'] . '/auth/oidc/connect/token', [
        'Content-Type: application/x-www-form-urlencoded',
        'Accept: application/json',
    ], http_build_query([
        'client_id' => $cfg['client_id'],
        'client_secret' => $cfg['client_secret'],
        'scope' => 'service-provider',
        'grant_type' => 'client_credentials',
    ]));
    $data = json_decode($body, true);
    if ($status < 200 || $status >= 300 || !is_array($data) || empty($data['access_token'])) {
        $e = new RelationshipsSherwebError('Sherweb refused the API credentials (HTTP ' . $status . '). Check client_id / client_secret in sherweb-config.php'
            . (is_array($data) && !empty($data['error']) ? ' (' . $data['error'] . ')' : '') . '.');
        $e->fatal = true;
        throw $e;
    }
    $dir = dirname($cache);
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    @file_put_contents($cache, json_encode([
        'access_token' => (string) $data['access_token'],
        'expires_at' => time() + max(60, (int) ($data['expires_in'] ?? 3600)),
    ]), LOCK_EX);
    @chmod($cache, 0600);
    return (string) $data['access_token'];
}

/** GET a Service Provider API path, e.g. "/service-provider/v1/customers". */
function relationships_sherweb_get(string $path, array $query = []): array
{
    return relationships_sherweb_request('GET', $path, $query);
}

/**
 * Any Service Provider API call. $jsonBody (POST) is sent as JSON. Added 2026-12-07 for the
 * Provided Licenses catalog, whose pricing call (GetCustomerCatalogItemsPricingInformation) is a
 * read-only POST. Same retries and error handling as before for every caller.
 */
function relationships_sherweb_request(string $method, string $path, array $query = [], ?array $jsonBody = null): array
{
    $cfg = relationships_sherweb_config();
    $url = $cfg['base_url'] . $path . ($query ? '?' . http_build_query($query) : '');
    $token = relationships_sherweb_token();
    $payload = $jsonBody === null ? null : (string) json_encode($jsonBody);
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $headers = [
            'Authorization: Bearer ' . $token,
            'Ocp-Apim-Subscription-Key: ' . $cfg['subscription_key'],
            'Accept: application/json',
            'Accept-Language: en',
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        [$status, $body] = relationships_sherweb_http($method, $url, $headers, $payload);
        if ($status === 401 && $attempt === 0) { // token revoked/expired early: get a fresh one once
            $token = relationships_sherweb_token(true);
            continue;
        }
        if ($status === 429 && $attempt < 2) {
            sleep(isset($GLOBALS['relationships_sherweb_transport']) ? 0 : 15);
            continue;
        }
        $data = json_decode($body, true);
        if ($status === 401 || $status === 403) {
            $e = new RelationshipsSherwebError('Sherweb rejected the request (HTTP ' . $status . '). Check subscription_key in sherweb-config.php, and that the key has Service Provider API access.');
            $e->fatal = true;
            throw $e;
        }
        if ($status === 429) {
            $e = new RelationshipsSherwebError('Sherweb is rate limiting requests (HTTP 429). The rest will be picked up on the next sync.');
            $e->fatal = true;
            throw $e;
        }
        if ($status < 200 || $status >= 300) {
            $msg = '';
            if (is_array($data)) {
                $msg = (string) ($data['detail'] ?? $data['title'] ?? $data['message'] ?? '');
            }
            throw new RelationshipsSherwebError('Sherweb returned HTTP ' . $status . ($msg !== '' ? ': ' . $msg : '.'));
        }
        return is_array($data) ? $data : [];
    }
    throw new RelationshipsSherwebError('Sherweb request failed after retries.');
}

/* ------------------------------------------------------------------ parsing */

function relationships_sherweb_ymd($v): ?string
{
    if (!is_string($v) || $v === '') {
        return null;
    }
    return preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m) ? $m[1] : null;
}

/** Microsoft product? Vendor on the SKU composition first, then the product name. */
function relationships_sherweb_is_microsoft(array $item): bool
{
    foreach ((array) ($item['skuComposition'] ?? []) as $part) {
        if (is_array($part) && stripos((string) ($part['vendorName'] ?? ''), 'microsoft') !== false) {
            return true;
        }
    }
    $name = (string) ($item['productName'] ?? '') . ' ' . (string) ($item['description'] ?? '');
    return preg_match('/\b(microsoft|office 365|m365|exchange online|sharepoint|onedrive|teams|defender|entra|intune|copilot|dynamics 365|power bi|power apps|power automate|visio|project plan|windows 365|azure)\b/i', $name) === 1;
}

/** One GetCustomerSubscriptionsDetails item -> a sherweb_subscriptions row. */
function relationships_sherweb_subscription_row(array $item): array
{
    $term = is_array($item['commitmentTerm'] ?? null) ? $item['commitmentTerm'] : null;
    $renew = ($term !== null && is_array($term['renewalConfiguration'] ?? null)) ? $term['renewalConfiguration'] : null;
    $vendor = '';
    foreach ((array) ($item['skuComposition'] ?? []) as $part) {
        if (is_array($part) && !empty($part['vendorName'])) { $vendor = (string) $part['vendorName']; break; }
    }
    return [
        'id' => (string) ($item['id'] ?? ''),
        'product_name' => (string) ($item['productName'] ?? ''),
        'description' => (string) ($item['description'] ?? ''),
        'sku' => (string) ($item['sku'] ?? ''),
        'quantity' => (int) ($item['quantity'] ?? 0),
        'purchase_date' => relationships_sherweb_ymd($item['purchaseDate'] ?? null),
        'term_type' => $term !== null ? (string) ($term['type'] ?? '') : null,
        'term_end_date' => $term !== null ? relationships_sherweb_ymd($term['termEndDate'] ?? null) : null,
        'auto_renew' => $term === null ? null : ($renew !== null ? 1 : 0),
        'renewal_date' => $renew !== null ? relationships_sherweb_ymd($renew['renewalDate'] ?? null) : null,
        'scheduled_quantity' => ($renew !== null && isset($renew['scheduledQuantity'])) ? (int) $renew['scheduledQuantity'] : null,
        'renew_to_est' => ($renew !== null && !empty($renew['renewToExtendedServiceTerm'])) ? 1 : 0,
        'est_status' => (string) ($item['estStatus'] ?? ''),
        'vendor_name' => $vendor,
        'is_microsoft' => relationships_sherweb_is_microsoft($item) ? 1 : 0,
    ];
}

/* ------------------------------------------------------------------ matching */

/** Lower-case, "&" -> "and", drop punctuation and company suffixes (same rule as the IT Glue / Automate matches). */
function relationships_sherweb_norm(string $n): string
{
    $n = mb_strtolower(trim($n));
    $n = str_replace('&', ' and ', $n);
    $n = preg_replace('/[^a-z0-9 ]+/', ' ', $n);
    $n = preg_replace('/\b(llc|inc|incorporated|corp|corporation|co|company|ltd|pllc|pc|llp|the)\b/', ' ', (string) $n);
    return trim((string) preg_replace('/\s+/', ' ', (string) $n));
}

/** Relationships customers a Sherweb account may match: not hidden duplicates, not excluded. Prospects sort last. */
function relationships_sherweb_match_candidates(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT id, name, COALESCE(is_prospect_only, 0) AS is_prospect_only
         FROM customers
         WHERE COALESCE(is_duplicate_hidden, 0) = 0 AND COALESCE(cw_bucket, '') != 'excluded'
         ORDER BY COALESCE(is_prospect_only, 0) ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['norm'] = relationships_sherweb_norm((string) $r['name']);
    }
    unset($r);
    return $rows;
}

/** [customer_id|null, method ''|'name'|'contains'] for one Sherweb display name. */
function relationships_sherweb_match_name(string $displayName, array $candidates): array
{
    $want = relationships_sherweb_norm($displayName);
    if ($want === '') {
        return [null, ''];
    }
    foreach ($candidates as $c) { // candidates are ordered clients-before-prospects, so a client wins a tie
        if ($c['norm'] === $want) {
            return [(int) $c['id'], 'name'];
        }
    }
    if (mb_strlen($want) < 4) {
        return [null, ''];
    }
    $hits = [];
    foreach ($candidates as $c) {
        if (mb_strlen($c['norm']) < 4) {
            continue;
        }
        if (str_contains($c['norm'], $want) || str_contains($want, $c['norm'])) {
            $hits[(int) $c['id']] = $c;
        }
    }
    if (count($hits) > 1) { // prefer a unique non-prospect among several
        $clients = array_filter($hits, static fn (array $c): bool => (int) $c['is_prospect_only'] === 0);
        $hits = count($clients) >= 1 ? $clients : $hits;
    }
    return count($hits) === 1 ? [(int) array_key_first($hits), 'contains'] : [null, ''];
}

/** Re-runs matching for every Sherweb customer. Manual links always win. */
function relationships_sherweb_match_all(PDO $pdo): void
{
    $candidates = relationships_sherweb_match_candidates($pdo);
    $manual = [];
    foreach ($pdo->query('SELECT sherweb_id, customer_id FROM sherweb_customer_links')->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $manual[(string) $l['sherweb_id']] = $l['customer_id'] === null ? null : (int) $l['customer_id'];
    }
    $upd = $pdo->prepare('UPDATE sherweb_customers SET customer_id = :cid, match_method = :m WHERE sherweb_id = :sid');
    foreach ($pdo->query('SELECT sherweb_id, display_name FROM sherweb_customers')->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $sid = (string) $s['sherweb_id'];
        if (array_key_exists($sid, $manual)) {
            // customer_id NULL on a manual link = "not a client we track" (e.g. an internal/test tenant).
            $upd->execute([':cid' => $manual[$sid], ':m' => $manual[$sid] === null ? 'ignored' : 'manual', ':sid' => $sid]);
            continue;
        }
        [$cid, $method] = relationships_sherweb_match_name((string) $s['display_name'], $candidates);
        $upd->execute([':cid' => $cid, ':m' => $method, ':sid' => $sid]);
    }
}

/* ------------------------------------------------------------------ sync */

function relationships_sherweb_meta_set(PDO $pdo, string $key, ?string $value): void
{
    $pdo->prepare('INSERT INTO cw_sync_meta (key, value) VALUES (:k, :v) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([':k' => $key, ':v' => $value]);
}

function relationships_sherweb_meta_get(PDO $pdo, string $key): ?string
{
    $stmt = $pdo->prepare('SELECT value FROM cw_sync_meta WHERE key = :k');
    $stmt->execute([':k' => $key]);
    $v = $stmt->fetchColumn();
    return $v === false || $v === null ? null : (string) $v;
}

/**
 * Step 1: pull the customer list, upsert it, drop customers Sherweb no longer
 * returns (and their subscriptions), re-run matching, and queue every
 * non-suspended customer for a subscription fetch. Returns ['total' => queued].
 */
function relationships_sherweb_sync_start(PDO $pdo): array
{
    $resp = relationships_sherweb_get('/service-provider/v1/customers');
    $items = array_values(array_filter((array) ($resp['items'] ?? []), 'is_array'));
    $now = gmdate('Y-m-d H:i:s');
    // seen_at holds this run's id, not just the time, so "not seen in this
    // run" is exact even when two syncs start within the same second.
    $runId = $now . ' #' . bin2hex(random_bytes(4));
    $pdo->beginTransaction();
    try {
        $up = $pdo->prepare(
            'INSERT INTO sherweb_customers (sherweb_id, display_name, path_json, suspended_on, city, region, queued, seen_at)
             VALUES (:sid, :name, :path, :susp, :city, :region, :q, :now)
             ON CONFLICT(sherweb_id) DO UPDATE SET display_name = excluded.display_name, path_json = excluded.path_json,
                 suspended_on = excluded.suspended_on, city = excluded.city, region = excluded.region,
                 queued = excluded.queued, seen_at = excluded.seen_at'
        );
        $seen = [];
        foreach ($items as $c) {
            $sid = (string) ($c['id'] ?? '');
            if ($sid === '') {
                continue;
            }
            $seen[] = $sid;
            $info = is_array($c['customerCompanyInformation'] ?? null) ? $c['customerCompanyInformation'] : [];
            $suspended = relationships_sherweb_ymd($c['suspendedOn'] ?? null);
            $up->execute([
                ':sid' => $sid,
                ':name' => (string) ($c['displayName'] ?? ''),
                ':path' => json_encode(array_values((array) ($c['path'] ?? []))),
                ':susp' => $suspended,
                ':city' => (string) ($info['city'] ?? ''),
                ':region' => (string) ($info['region'] ?? ''),
                ':q' => $suspended === null ? 1 : 0,
                ':now' => $runId,
            ]);
        }
        // Gone from Sherweb (or the call returned nothing at all -- then keep everything rather than wipe the board).
        if ($seen !== []) {
            $pdo->prepare('DELETE FROM sherweb_subscriptions WHERE sherweb_customer_id IN (SELECT sherweb_id FROM sherweb_customers WHERE COALESCE(seen_at, \'\') != :run)')->execute([':run' => $runId]);
            $pdo->prepare('DELETE FROM sherweb_customers WHERE COALESCE(seen_at, \'\') != :run')->execute([':run' => $runId]);
        }
        // Suspended accounts don't renew anything -- clear their subscriptions so they raise no card.
        $pdo->exec('DELETE FROM sherweb_subscriptions WHERE sherweb_customer_id IN (SELECT sherweb_id FROM sherweb_customers WHERE suspended_on IS NOT NULL)');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    relationships_sherweb_match_all($pdo);
    relationships_sherweb_meta_set($pdo, 'sherweb_sync_started_at', $now);
    $total = (int) $pdo->query('SELECT COUNT(*) FROM sherweb_customers WHERE queued = 1')->fetchColumn();
    return ['total' => $total, 'customers' => count($seen)];
}

/**
 * Step 2 (repeat until done): fetch subscriptions for up to $limit queued
 * customers. A per-customer error is recorded on that customer and the sync
 * moves on; a fatal one (bad keys, rate limit) stops this batch with the
 * rest still queued.
 */
function relationships_sherweb_sync_step(PDO $pdo, int $limit = 20): array
{
    $limit = max(1, min(100, $limit));
    $stmt = $pdo->prepare('SELECT sherweb_id, display_name FROM sherweb_customers WHERE queued = 1 ORDER BY display_name LIMIT :n');
    $stmt->bindValue(':n', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $batch = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $processed = 0;
    $errors = [];
    $fatal = null;
    $ins = $pdo->prepare(
        'INSERT INTO sherweb_subscriptions (id, sherweb_customer_id, product_name, description, sku, quantity, purchase_date,
             term_type, term_end_date, auto_renew, renewal_date, scheduled_quantity, renew_to_est, est_status, vendor_name, is_microsoft, synced_at)
         VALUES (:id, :scid, :product_name, :description, :sku, :quantity, :purchase_date,
             :term_type, :term_end_date, :auto_renew, :renewal_date, :scheduled_quantity, :renew_to_est, :est_status, :vendor_name, :is_microsoft, :now)'
    );
    $done = $pdo->prepare('UPDATE sherweb_customers SET queued = 0, synced_at = :now, sync_error = :err WHERE sherweb_id = :sid');
    foreach ($batch as $c) {
        $sid = (string) $c['sherweb_id'];
        $now = gmdate('Y-m-d H:i:s');
        try {
            $resp = relationships_sherweb_get('/service-provider/v1/billing/subscriptions/details', ['customerId' => $sid]);
        } catch (RelationshipsSherwebError $e) {
            if ($e->fatal) {
                $fatal = $e->getMessage();
                break;
            }
            $done->execute([':now' => $now, ':err' => $e->getMessage(), ':sid' => $sid]);
            $errors[] = ['customer' => (string) $c['display_name'], 'error' => $e->getMessage()];
            $processed++;
            continue;
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM sherweb_subscriptions WHERE sherweb_customer_id = :sid')->execute([':sid' => $sid]);
            foreach ((array) ($resp['items'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $row = relationships_sherweb_subscription_row($item);
                if ($row['id'] === '') {
                    continue;
                }
                $params = [':scid' => $sid, ':now' => $now];
                foreach ($row as $k => $v) {
                    $params[':' . $k] = $v;
                }
                $ins->execute($params);
            }
            $done->execute([':now' => $now, ':err' => null, ':sid' => $sid]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $processed++;
    }
    $remaining = (int) $pdo->query('SELECT COUNT(*) FROM sherweb_customers WHERE queued = 1')->fetchColumn();
    if ($remaining === 0 && $fatal === null) {
        relationships_sherweb_meta_set($pdo, 'sherweb_last_synced_at', gmdate('Y-m-d H:i:s'));
    }
    return ['processed' => $processed, 'remaining' => $remaining, 'done' => $remaining === 0 || $fatal !== null, 'errors' => $errors, 'fatal' => $fatal];
}

/* ------------------------------------------------------------------ renewals */

function relationships_sherweb_today(): string
{
    return $GLOBALS['relationships_sherweb_today'] ?? (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->format('Y-m-d');
}

function relationships_sherweb_days_between(string $fromYmd, string $toYmd): int
{
    $a = new DateTimeImmutable($fromYmd . ' 00:00:00', new DateTimeZone('UTC'));
    $b = new DateTimeImmutable($toYmd . ' 00:00:00', new DateTimeZone('UTC'));
    return (int) round(($b->getTimestamp() - $a->getTimestamp()) / 86400);
}

/** What happens at the end of the term, as one short word for the card. */
function relationships_sherweb_change(array $s): string
{
    if ((int) ($s['auto_renew'] ?? 0) === 0) {
        return 'cancelling';
    }
    if ($s['scheduled_quantity'] !== null && (int) $s['scheduled_quantity'] !== (int) $s['quantity']) {
        return 'quantity_change';
    }
    return 'renewing';
}

/** Card-facing subscription shape (shared by the renewals board and the per-client card). */
function relationships_sherweb_subscription_out(array $s, string $today): array
{
    return [
        'id' => (string) $s['id'],
        'product_name' => (string) $s['product_name'],
        'sku' => (string) $s['sku'],
        'quantity' => (int) $s['quantity'],
        'term_type' => $s['term_type'],
        'term_end_date' => $s['term_end_date'],
        'days_left' => $s['term_end_date'] ? relationships_sherweb_days_between($today, (string) $s['term_end_date']) : null,
        'auto_renew' => $s['auto_renew'] === null ? null : (bool) $s['auto_renew'],
        'renewal_date' => $s['renewal_date'],
        'scheduled_quantity' => $s['scheduled_quantity'] === null ? null : (int) $s['scheduled_quantity'],
        'renew_to_est' => (bool) $s['renew_to_est'],
        'is_microsoft' => (bool) $s['is_microsoft'],
        'vendor_name' => (string) $s['vendor_name'],
        'change' => $s['term_end_date'] ? relationships_sherweb_change($s) : null,
    ];
}

/**
 * Subscriptions whose commitment term ends between today and today +
 * warning_days, limited to the alerting term types (and Microsoft, unless
 * configured otherwise), for active (non-suspended) Sherweb customers.
 */
function relationships_sherweb_due_rows(PDO $pdo, ?string $today = null): array
{
    $today = $today ?? relationships_sherweb_today();
    $set = relationships_sherweb_settings();
    $until = (new DateTimeImmutable($today))->modify('+' . $set['warning_days'] . ' days')->format('Y-m-d');
    $types = $set['alert_term_types'] ?: ['Annual'];
    $ph = [];
    $params = [':today' => $today, ':until' => $until];
    foreach ($types as $i => $t) {
        $ph[] = ':tt' . $i;
        $params[':tt' . $i] = $t;
    }
    $sql = 'SELECT s.*, sc.display_name AS sherweb_name, sc.customer_id, sc.match_method
            FROM sherweb_subscriptions s
            JOIN sherweb_customers sc ON sc.sherweb_id = s.sherweb_customer_id
            WHERE sc.suspended_on IS NULL AND COALESCE(sc.match_method, \'\') != \'ignored\'
              AND s.term_end_date IS NOT NULL AND s.term_end_date >= :today AND s.term_end_date <= :until
              AND s.term_type IN (' . implode(',', $ph) . ')'
            . ($set['microsoft_only'] ? ' AND s.is_microsoft = 1' : '')
            . ' ORDER BY s.term_end_date ASC, s.product_name ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The renewal board: one card per matched client (territory-scoped), soonest
 * first, plus -- for admins -- the unmatched Sherweb accounts that also have
 * a renewal coming, so nothing slips through a name mismatch.
 */
function relationships_sherweb_renewals(PDO $pdo, ?array $allowedTerritories, bool $includeUnmatched, ?string $today = null): array
{
    $today = $today ?? relationships_sherweb_today();
    $set = relationships_sherweb_settings();
    $rows = relationships_sherweb_due_rows($pdo, $today);

    $byCustomer = [];
    $unmatched = [];
    foreach ($rows as $r) {
        $sub = relationships_sherweb_subscription_out($r, $today);
        if ($r['customer_id'] === null) {
            $k = (string) $r['sherweb_customer_id'];
            $unmatched[$k] ??= ['sherweb_customer_id' => $k, 'sherweb_name' => (string) $r['sherweb_name'], 'subscriptions' => []];
            $unmatched[$k]['subscriptions'][] = $sub;
            continue;
        }
        $cid = (int) $r['customer_id'];
        $byCustomer[$cid] ??= ['customer_id' => $cid, 'sherweb_names' => [], 'subscriptions' => []];
        $byCustomer[$cid]['sherweb_names'][(string) $r['sherweb_name']] = true;
        $byCustomer[$cid]['subscriptions'][] = $sub;
    }

    $cards = [];
    if ($byCustomer !== []) {
        $ids = array_keys($byCustomer);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $cust = $pdo->prepare("SELECT id, name, territory_name, is_peoplefirst FROM customers WHERE id IN ($ph)");
        $cust->execute($ids);
        $custRows = [];
        foreach ($cust->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $custRows[(int) $c['id']] = $c;
        }
        // A meeting counts once it is logged inside the renewal window
        // (warning_days + 15 days of slack before the term ends, so a
        // meeting set a little early still clears the card).
        $meet = $pdo->prepare(
            "SELECT id, subject, meeting_date, created_at FROM customer_meetings
             WHERE customer_id = :cid AND cancelled_at IS NULL AND date(created_at) >= :since
               AND id NOT IN (SELECT email_todos_meeting_id FROM customers WHERE email_todos_meeting_id IS NOT NULL)
             ORDER BY created_at DESC LIMIT 1"
        );
        foreach ($byCustomer as $cid => $g) {
            $c = $custRows[$cid] ?? null;
            if ($c === null) {
                continue;
            }
            if ($allowedTerritories !== null && !in_array((string) $c['territory_name'], $allowedTerritories, true)) {
                continue;
            }
            $next = (string) $g['subscriptions'][0]['term_end_date']; // rows are ordered by term end
            $since = (new DateTimeImmutable($next))->modify('-' . ($set['warning_days'] + 15) . ' days')->format('Y-m-d');
            $meet->execute([':cid' => $cid, ':since' => $since]);
            $m = $meet->fetch(PDO::FETCH_ASSOC) ?: null;
            $licenses = 0;
            $cancelling = 0;
            foreach ($g['subscriptions'] as $s) {
                $licenses += $s['quantity'];
                if ($s['change'] === 'cancelling') { $cancelling++; }
            }
            $cards[] = [
                'customer_id' => $cid,
                'customer_name' => (string) $c['name'],
                'territory_name' => $c['territory_name'],
                'is_peoplefirst' => (bool) $c['is_peoplefirst'],
                'sherweb_names' => array_keys($g['sherweb_names']),
                'next_term_end_date' => $next,
                'days_left' => relationships_sherweb_days_between($today, $next),
                'license_count' => $licenses,
                'cancelling_count' => $cancelling,
                'subscriptions' => $g['subscriptions'],
                'meeting' => $m ? ['id' => (int) $m['id'], 'subject' => (string) $m['subject'], 'meeting_date' => (string) $m['meeting_date']] : null,
                'status' => $m ? 'meeting_set' : 'needs_meeting',
            ];
        }
    }
    usort($cards, static function (array $a, array $b): int {
        // Unhandled first, then soonest.
        return [$a['status'] === 'meeting_set', $a['next_term_end_date'], $a['customer_name']]
            <=> [$b['status'] === 'meeting_set', $b['next_term_end_date'], $b['customer_name']];
    });

    return [
        'today' => $today,
        'warning_days' => $set['warning_days'],
        'alert_term_types' => $set['alert_term_types'],
        'cards' => $cards,
        'unmatched' => $includeUnmatched ? array_values($unmatched) : [],
        'unmatched_count' => count($unmatched),
        'last_synced_at' => relationships_sherweb_meta_get($pdo, 'sherweb_last_synced_at'),
    ];
}

/** Front-page gauge numbers (territory-scoped, same as every other count on that page). */
function relationships_sherweb_gauge(PDO $pdo, ?array $allowedTerritories): array
{
    $r = relationships_sherweb_renewals($pdo, $allowedTerritories, false);
    $needs = 0;
    foreach ($r['cards'] as $c) {
        if ($c['status'] === 'needs_meeting') { $needs++; }
    }
    return [
        'key' => 'm365_renewals',
        'label' => 'M365 Renewals ≤ ' . $r['warning_days'] . ' Days',
        'format' => 'renewals',
        'value' => count($r['cards']),
        'needs_meeting' => $needs,
        'configured' => relationships_sherweb_is_configured(),
        'last_synced_at' => $r['last_synced_at'],
    ];
}

/** Everything Sherweb knows about one Relationships customer (the client's own Microsoft 365 Licenses card). */
function relationships_sherweb_customer_detail(PDO $pdo, int $customerId, ?string $today = null): array
{
    $today = $today ?? relationships_sherweb_today();
    $set = relationships_sherweb_settings();
    $acct = $pdo->prepare('SELECT sherweb_id, display_name, match_method, suspended_on, synced_at, sync_error FROM sherweb_customers WHERE customer_id = :cid ORDER BY display_name');
    $acct->execute([':cid' => $customerId]);
    $accounts = $acct->fetchAll(PDO::FETCH_ASSOC);
    $subs = [];
    if ($accounts !== []) {
        $ids = array_column($accounts, 'sherweb_id');
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT * FROM sherweb_subscriptions WHERE sherweb_customer_id IN ($ph)
                               ORDER BY CASE WHEN term_end_date IS NULL THEN 1 ELSE 0 END, term_end_date ASC, product_name ASC");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $o = relationships_sherweb_subscription_out($s, $today);
            $o['alerting'] = $o['days_left'] !== null && $o['days_left'] >= 0 && $o['days_left'] <= $set['warning_days']
                && in_array((string) $o['term_type'], $set['alert_term_types'], true)
                && (!$set['microsoft_only'] || $o['is_microsoft']);
            $subs[] = $o;
        }
    }
    return [
        'matched' => $accounts !== [],
        'accounts' => array_map(static fn (array $a): array => [
            'sherweb_id' => (string) $a['sherweb_id'],
            'name' => (string) $a['display_name'],
            'match_method' => (string) $a['match_method'],
            'suspended' => $a['suspended_on'] !== null,
            'synced_at' => $a['synced_at'],
            'sync_error' => $a['sync_error'],
        ], $accounts),
        'subscriptions' => $subs,
        'warning_days' => $set['warning_days'],
        'last_synced_at' => relationships_sherweb_meta_get($pdo, 'sherweb_last_synced_at'),
    ];
}

/** Admin list: every Sherweb account with how (or whether) it matched. */
function relationships_sherweb_accounts(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT sc.sherweb_id, sc.display_name, sc.customer_id, sc.match_method, sc.suspended_on, sc.synced_at, sc.sync_error,
                c.name AS customer_name,
                (SELECT COUNT(*) FROM sherweb_subscriptions s WHERE s.sherweb_customer_id = sc.sherweb_id) AS subscription_count
         FROM sherweb_customers sc
         LEFT JOIN customers c ON c.id = sc.customer_id
         ORDER BY CASE WHEN sc.customer_id IS NULL AND COALESCE(sc.match_method, '') != 'ignored' THEN 0 ELSE 1 END, sc.display_name"
    )->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn (array $r): array => [
        'sherweb_id' => (string) $r['sherweb_id'],
        'name' => (string) $r['display_name'],
        'customer_id' => $r['customer_id'] === null ? null : (int) $r['customer_id'],
        'customer_name' => $r['customer_name'],
        'match_method' => (string) $r['match_method'],
        'suspended' => $r['suspended_on'] !== null,
        'subscription_count' => (int) $r['subscription_count'],
        'sync_error' => $r['sync_error'],
    ], $rows);
}

/** Admin: pin a Sherweb account to a customer ($customerId > 0), mark it "not a client" (0), or clear the pin (null). */
function relationships_sherweb_set_link(PDO $pdo, string $sherwebId, ?int $customerId, string $byName): void
{
    $exists = $pdo->prepare('SELECT 1 FROM sherweb_customers WHERE sherweb_id = :sid');
    $exists->execute([':sid' => $sherwebId]);
    if ($exists->fetchColumn() === false) {
        throw new RelationshipsSherwebError('That Sherweb account is not in the last sync.');
    }
    if ($customerId === null) {
        $pdo->prepare('DELETE FROM sherweb_customer_links WHERE sherweb_id = :sid')->execute([':sid' => $sherwebId]);
    } else {
        if ($customerId > 0) {
            $c = $pdo->prepare('SELECT 1 FROM customers WHERE id = :id');
            $c->execute([':id' => $customerId]);
            if ($c->fetchColumn() === false) {
                throw new RelationshipsSherwebError('Customer not found.');
            }
        }
        $pdo->prepare(
            "INSERT INTO sherweb_customer_links (sherweb_id, customer_id, linked_by, linked_at) VALUES (:sid, :cid, :by, datetime('now'))
             ON CONFLICT(sherweb_id) DO UPDATE SET customer_id = excluded.customer_id, linked_by = excluded.linked_by, linked_at = excluded.linked_at"
        )->execute([':sid' => $sherwebId, ':cid' => $customerId > 0 ? $customerId : null, ':by' => $byName]);
    }
    relationships_sherweb_match_all($pdo);
}

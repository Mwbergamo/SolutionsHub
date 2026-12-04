<?php
// CLI-only: php relationships/api/tests/sherweb-test.php
//
// Covers the 2026-12-04 Sherweb (Cumulus) M365 renewal integration against
// a fake Sherweb API (no network) and a throwaway in-memory database (the
// live relationships.sqlite is never opened): token + headers, the
// two-step sync, suspended / vanished accounts, name matching and manual
// links, the 30-day renewal window, Monthly / non-Microsoft filtering,
// "cancelling" / quantity-change flags, territory scoping, and the
// "Meeting set" state.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../sherweb-core.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
    else echo "ok   $label\n";
}

$GLOBALS['relationships_sherweb_config_override'] = ['client_id' => 'cid', 'client_secret' => 'sec', 'subscription_key' => 'subkey'];
$GLOBALS['relationships_sherweb_token_cache'] = tempnam(sys_get_temp_dir(), 'swtok');
@unlink($GLOBALS['relationships_sherweb_token_cache']);
$GLOBALS['relationships_sherweb_today'] = '2026-12-04';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
relationships_migrate($pdo);
$pdo->exec('DELETE FROM customers');
$addCust = $pdo->prepare('INSERT INTO customers (id, name, is_mock, territory_name, is_prospect_only) VALUES (:id, :n, 0, :t, :p)');
foreach ([
    [1, 'Acme Dental, LLC', 'North', 0],
    [2, 'Blue Ridge Law Group', 'South', 0],
    [3, 'Carter & Sons Plumbing', 'North', 0],
    [4, 'Acme Dental', 'North', 1],          // prospect twin: the client must win the tie
    [5, 'Delta Holdings', 'North', 0],
] as [$id, $n, $t, $p]) {
    $addCust->execute([':id' => $id, ':n' => $n, ':t' => $t, ':p' => $p]);
}

function sub(string $id, string $name, int $qty, ?array $term, string $vendor = 'Microsoft'): array {
    return ['id' => $id, 'productName' => $name, 'description' => $name, 'sku' => 'SKU-' . $id, 'quantity' => $qty,
        'renewalSettingsConfigurable' => true, 'purchaseDate' => '2025-12-20T10:00:00.0000000', 'estStatus' => 'None',
        'commitmentTerm' => $term, 'committedMinimalQuantities' => [], 'skuComposition' => [['vendorName' => $vendor, 'vendorProductId' => 'x']]];
}
function annual(string $end, ?array $renew = ['renewalDate' => null, 'scheduledQuantity' => null]): array {
    if ($renew !== null && $renew['renewalDate'] === null) {
        $renew['renewalDate'] = (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
    }
    return ['type' => 'Annual', 'termEndDate' => $end, 'renewalConfiguration' => $renew];
}

$customersResp = ['items' => [
    ['id' => 'sw-acme', 'displayName' => 'Acme Dental LLC', 'path' => ['CodeBlue'], 'suspendedOn' => null, 'customerCompanyInformation' => ['city' => 'Tampa']],
    ['id' => 'sw-blue', 'displayName' => 'Blue Ridge Law', 'path' => [], 'suspendedOn' => null],             // "contains" match
    ['id' => 'sw-carter', 'displayName' => 'Carter and Sons Plumbing Inc.', 'path' => [], 'suspendedOn' => null], // & vs and
    ['id' => 'sw-zed', 'displayName' => 'Zed Unknown Partners', 'path' => [], 'suspendedOn' => null],        // unmatched
    ['id' => 'sw-old', 'displayName' => 'Delta Holdings', 'path' => [], 'suspendedOn' => '2026-06-01T00:00:00'], // suspended
]];
$subsResp = [
    'sw-acme' => ['items' => [
        sub('a1', 'Microsoft 365 Business Premium', 12, annual('2026-12-20', ['renewalDate' => '2026-12-21', 'scheduledQuantity' => 10])),
        sub('a2', 'Exchange Online (Plan 1)', 3, annual('2027-03-01')),                     // outside window
        sub('a3', 'Microsoft 365 Business Basic', 5, ['type' => 'Monthly', 'termEndDate' => '2026-12-10', 'renewalConfiguration' => ['renewalDate' => '2026-12-11']]), // monthly
        sub('a4', 'Acronis Cyber Protect', 12, annual('2026-12-15'), 'Acronis'),              // not Microsoft
    ]],
    'sw-blue' => ['items' => [
        sub('b1', 'Microsoft 365 E3', 40, annual('2027-01-03', null)),                         // cancelling, day 30
        sub('b2', 'Azure plan', 1, null),                                                       // no commitment
    ]],
    'sw-carter' => ['items' => [
        sub('c1', 'Microsoft 365 Business Standard', 7, annual('2026-12-04')),                 // ends today
        sub('c2', 'Microsoft Teams Essentials', 2, annual('2026-12-03')),                      // already past
    ]],
    'sw-zed' => ['items' => [sub('z1', 'Microsoft 365 Business Premium', 4, annual('2026-12-28'))]],
];

$calls = [];
$failCustomer = null;
$GLOBALS['relationships_sherweb_transport'] = function (string $method, string $url, array $headers, ?string $body) use (&$calls, $customersResp, $subsResp, &$failCustomer): array {
    $calls[] = [$method, $url, $headers, $body];
    if (str_ends_with($url, '/auth/oidc/connect/token')) {
        return [200, json_encode(['access_token' => 'tok-1', 'expires_in' => 3600, 'token_type' => 'Bearer'])];
    }
    if (!in_array('Authorization: Bearer tok-1', $headers, true) || !in_array('Ocp-Apim-Subscription-Key: subkey', $headers, true)) {
        return [401, '{}'];
    }
    if (str_ends_with($url, '/service-provider/v1/customers')) {
        return [200, json_encode($customersResp)];
    }
    if (preg_match('#/billing/subscriptions/details\?customerId=([^&]+)#', $url, $m)) {
        $id = urldecode($m[1]);
        if ($id === $failCustomer) { return [500, json_encode(['title' => 'boom'])]; }
        return [200, json_encode($subsResp[$id] ?? ['items' => []])];
    }
    return [404, '{}'];
};

// ---------------------------------------------------------------- pure helpers
check('norm: suffix + punctuation', relationships_sherweb_norm('Acme Dental, LLC.'), 'acme dental');
check('norm: & -> and', relationships_sherweb_norm('Carter & Sons'), 'carter and sons');
check('microsoft: by vendor', relationships_sherweb_is_microsoft(sub('x', 'Thing', 1, null)), true);
check('microsoft: other vendor', relationships_sherweb_is_microsoft(sub('x', 'Keeper Business', 1, null, 'Keeper')), false);
check('microsoft: name fallback', relationships_sherweb_is_microsoft(['productName' => 'Office 365 E1']), true);
$row = relationships_sherweb_subscription_row(sub('r', 'M365', 9, annual('2026-12-20', null)));
check('row: no renewal config -> auto_renew 0', [$row['auto_renew'], $row['renewal_date'], $row['term_end_date']], [0, null, '2026-12-20']);
$row = relationships_sherweb_subscription_row(sub('r', 'Azure', 1, null));
check('row: no commitment -> nulls', [$row['term_type'], $row['term_end_date'], $row['auto_renew']], [null, null, null]);

// ---------------------------------------------------------------- sync
$start = relationships_sherweb_sync_start($pdo);
check('sync_start: 5 customers, 4 queued (suspended skipped)', [$start['customers'], $start['total']], [5, 4]);
check('token request: client credentials + scope', str_contains((string) $calls[0][3], 'scope=service-provider') && str_contains((string) $calls[0][3], 'grant_type=client_credentials'), true);
$failCustomer = 'sw-zed';
$step = relationships_sherweb_sync_step($pdo, 2);
check('sync_step 1: 2 done, 2 left', [$step['processed'], $step['remaining'], $step['done']], [2, 2, false]);
$step = relationships_sherweb_sync_step($pdo, 10);
check('sync_step 2: done, one per-customer error recorded', [$step['remaining'], $step['done'], count($step['errors']), $step['fatal']], [0, true, 1, null]);
check('sync: token fetched once (cached)', count(array_filter($calls, fn ($c) => str_ends_with($c[1], '/token'))), 1);
check('sync: last_synced_at set', relationships_sherweb_meta_get($pdo, 'sherweb_last_synced_at') !== null, true);
$failCustomer = null;
relationships_sherweb_sync_start($pdo);
relationships_sherweb_sync_step($pdo, 10);
check('sync: subscriptions stored', (int) $pdo->query('SELECT COUNT(*) FROM sherweb_subscriptions')->fetchColumn(), 9);

// ---------------------------------------------------------------- matching
$m = $pdo->query('SELECT sherweb_id, customer_id, match_method FROM sherweb_customers ORDER BY sherweb_id')->fetchAll(PDO::FETCH_ASSOC);
$m = array_column(array_map(fn ($r) => [$r['sherweb_id'], [$r['customer_id'] === null ? null : (int) $r['customer_id'], $r['match_method']]], $m), 1, 0);
check('match: exact name, client beats prospect twin', $m['sw-acme'], [1, 'name']);
check('match: contains', $m['sw-blue'], [2, 'contains']);
check('match: & vs and + Inc.', $m['sw-carter'], [3, 'name']);
check('match: unknown stays unmatched', $m['sw-zed'], [null, '']);

// ---------------------------------------------------------------- renewals board
$r = relationships_sherweb_renewals($pdo, null, true);
$names = array_column($r['cards'], 'customer_name');
check('board: three clients, soonest first', $names, ['Carter & Sons Plumbing', 'Acme Dental, LLC', 'Blue Ridge Law Group']);
$acme = $r['cards'][1];
check('board: Acme only the annual Microsoft one (monthly / Acronis / March left out)', array_column($acme['subscriptions'], 'id'), ['a1']);
check('board: Acme quantity change flagged', [$acme['subscriptions'][0]['change'], $acme['subscriptions'][0]['scheduled_quantity']], ['quantity_change', 10]);
check('board: Acme days left', $acme['days_left'], 16);
$blue = $r['cards'][2];
check('board: Blue Ridge cancelling at day 30 (window edge)', [$blue['subscriptions'][0]['change'], $blue['days_left'], $blue['cancelling_count']], ['cancelling', 30, 1]);
check('board: Carter ends today counts, yesterday does not', [array_column($r['cards'][0]['subscriptions'], 'id'), $r['cards'][0]['days_left']], [['c1'], 0]);
check('board: all need a meeting', array_unique(array_column($r['cards'], 'status')), ['needs_meeting']);
check('board: unmatched Zed listed for admins', [count($r['unmatched']), $r['unmatched'][0]['sherweb_name'] ?? null], [1, 'Zed Unknown Partners']);
check('board: suspended Delta raises nothing', in_array('Delta Holdings', $names, true), false);
$r2 = relationships_sherweb_renewals($pdo, ['South'], false);
check('board: territory scoped + no unmatched for non-admin', [array_column($r2['cards'], 'customer_name'), $r2['unmatched'], $r2['unmatched_count']], [['Blue Ridge Law Group'], [], 1]);

// ---------------------------------------------------------------- meeting set
$pdo->exec("INSERT INTO crc_users (id, name, email, password_hash) VALUES (1, 'Rep', 'rep@codebluetechnology.com', '')");
$pdo->exec("INSERT INTO customer_meetings (customer_id, subject, meeting_date, logged_by_user_id, logged_by_name, created_at) VALUES (1, 'Old QBR', '2026-06-01', 1, 'Rep', '2026-06-01 15:00:00')");
$r = relationships_sherweb_renewals($pdo, null, false);
check('meeting: an old meeting does not count', $r['cards'][0]['status'] . '/' . $r['cards'][1]['status'], 'needs_meeting/needs_meeting');
$pdo->exec("INSERT INTO customer_meetings (customer_id, subject, meeting_date, logged_by_user_id, logged_by_name, created_at) VALUES (1, 'M365 renewal review', '2026-12-09', 1, 'Rep', '2026-12-04 14:00:00')");
$r = relationships_sherweb_renewals($pdo, null, false);
$acme = array_values(array_filter($r['cards'], fn ($c) => $c['customer_id'] === 1))[0];
check('meeting: new meeting -> Meeting set', [$acme['status'], $acme['meeting']['subject'] ?? null], ['meeting_set', 'M365 renewal review']);
check('meeting: handled cards sort last', end($r['cards'])['customer_id'], 1);
$pdo->exec("UPDATE customer_meetings SET cancelled_at = '2026-12-04 15:00:00' WHERE subject = 'M365 renewal review'");
$r = relationships_sherweb_renewals($pdo, null, false);
check('meeting: cancelled meeting does not count', array_values(array_filter($r['cards'], fn ($c) => $c['customer_id'] === 1))[0]['status'], 'needs_meeting');

$g = relationships_sherweb_gauge($pdo, null);
check('gauge: counts', [$g['format'], $g['value'], $g['needs_meeting'], $g['configured']], ['renewals', 3, 3, true]);

// ---------------------------------------------------------------- manual links
relationships_sherweb_set_link($pdo, 'sw-zed', 5, 'Admin');
$r = relationships_sherweb_renewals($pdo, null, true);
check('link: Zed pinned to Delta Holdings -> card, no longer unmatched', [in_array('Delta Holdings', array_column($r['cards'], 'customer_name'), true), $r['unmatched_count']], [true, 0]);
relationships_sherweb_sync_start($pdo);
check('link: survives a re-sync', (int) $pdo->query("SELECT customer_id FROM sherweb_customers WHERE sherweb_id = 'sw-zed'")->fetchColumn(), 5);
relationships_sherweb_sync_step($pdo, 10);
relationships_sherweb_set_link($pdo, 'sw-blue', 0, 'Admin');
$r = relationships_sherweb_renewals($pdo, null, true);
check('link: "not a client" hides it everywhere', [in_array('Blue Ridge Law Group', array_column($r['cards'], 'customer_name'), true), $r['unmatched_count']], [false, 0]);
relationships_sherweb_set_link($pdo, 'sw-blue', null, 'Admin');
check('link: clear -> back to name match', $pdo->query("SELECT customer_id || '/' || match_method FROM sherweb_customers WHERE sherweb_id = 'sw-blue'")->fetchColumn(), '2/contains');

// ---------------------------------------------------------------- per-client card
$d = relationships_sherweb_customer_detail($pdo, 1);
check('detail: Acme matched, all 4 subscriptions, soonest first', [$d['matched'], array_column($d['subscriptions'], 'id')], [true, ['a3', 'a4', 'a1', 'a2']]);
check('detail: only a1 alerting', array_column(array_filter($d['subscriptions'], fn ($s) => $s['alerting']), 'id'), ['a1']);
check('detail: unmatched client', relationships_sherweb_customer_detail($pdo, 4)['matched'], false);

// ---------------------------------------------------------------- vanished + fatal errors
$customersResp['items'] = array_values(array_filter($customersResp['items'], fn ($c) => $c['id'] !== 'sw-carter'));
$GLOBALS['relationships_sherweb_transport'] = (function () use ($customersResp, $subsResp) {
    return function (string $method, string $url, array $headers, ?string $body) use ($customersResp, $subsResp): array {
        if (str_ends_with($url, '/token')) { return [200, json_encode(['access_token' => 'tok-1', 'expires_in' => 3600])]; }
        if (str_ends_with($url, '/customers')) { return [200, json_encode($customersResp)]; }
        return [429, '{}'];
    };
})();
relationships_sherweb_sync_start($pdo);
check('vanished: Carter and its subscriptions removed', (int) $pdo->query("SELECT COUNT(*) FROM sherweb_subscriptions WHERE sherweb_customer_id = 'sw-carter'")->fetchColumn(), 0);
$step = relationships_sherweb_sync_step($pdo, 10);
check('rate limit: batch stops, work stays queued, old data kept', [$step['processed'], $step['remaining'] > 0, $step['fatal'] !== null, (int) $pdo->query("SELECT COUNT(*) FROM sherweb_subscriptions WHERE sherweb_customer_id = 'sw-acme'")->fetchColumn()], [0, true, true, 4]);

$GLOBALS['relationships_sherweb_transport'] = fn () => [400, json_encode(['error' => 'invalid_client'])];
@unlink($GLOBALS['relationships_sherweb_token_cache']);
try { relationships_sherweb_sync_start($pdo); $msg = 'no error'; } catch (RelationshipsSherwebError $e) { $msg = $e->getMessage(); }
check('bad credentials: clear error', str_contains($msg, 'invalid_client'), true);

unset($GLOBALS['relationships_sherweb_config_override']);
@unlink($GLOBALS['relationships_sherweb_token_cache']);
echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);

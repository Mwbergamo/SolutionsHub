<?php
// CLI-only: php client-finance/api/tests/headlines-test.php
//
// headlines-core.php against in-memory databases: which accounts count as losing, year-over-year change, which
// agreement lines are flagged as repeating errors, and last month's Commissions losses.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../headlines-core.php';
require __DIR__ . '/../../../commissions/api/db.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . json_encode($got) . "\n  want: " . json_encode($want) . "\n"; }
    else echo "ok   $label\n";
}
$mem = static function (): PDO { $p = new PDO('sqlite::memory:'); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); return $p; };
$today = '2026-12-30';
$recap = $mem(); finance_recap_migrate($recap);
$com = $mem(); commissions_migrate($com);
$rel = $mem();
$rel->exec("CREATE TABLE customers (connectwise_id TEXT, name TEXT, billing_cadence TEXT, cw_bucket TEXT, is_duplicate_hidden INTEGER, is_prospect_only INTEGER);
    INSERT INTO customers VALUES ('1', 'Good Co', 'monthly', '', 0, 0), ('2', 'Loss Co', 'monthly', '', 0, 0), ('3', 'Annual Co', 'annual', '', 0, 0), ('4', 'Gone Co', 'monthly', 'excluded', 0, 0),
        ('5', 'CodeBlue Technology', 'monthly', '', 0, 0), ('6', 'Unbilled Co', 'monthly', '', 0, 0), (NULL, 'No link', 'monthly', '', 0, 0)");

$n = 0;
$bill = function (int $co, string $month, array $lines, string $type = 'agreement', string $apply = 'agreement') use ($recap, &$n): void {
    $n++;
    $sub = array_sum(array_map(static fn ($l) => $l[1] * $l[2], $lines));
    $recap->prepare('INSERT INTO invoices (id, month, invoice_date, cw_company_id, type, apply_to_type, total, subtotal) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$n, $month, "$month-01", $co, $type, $apply, $sub, $sub]);
    foreach ($lines as $l) {
        $recap->prepare('INSERT INTO products (invoice_id, part, quantity, unit_price, unit_cost, billable_option, ext_cost) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$n, $l[0], $l[1], $l[2], $l[3], $l[4] ?? 'billable', $l[5] ?? null]);
    }
};
$work = static fn (int $co, string $month, float $h) => $recap->prepare("INSERT INTO time_entries (month, entry_date, cw_company_id, status, billable_option, actual_hours, wip_hours, agreement_id) VALUES (?, ?, ?, 'billedagreement', 'billable', ?, ?, 9)")->execute([$month, "$month-05", $co, $h, $h]);

check('nothing before the first full sync', client_finance_headlines_build($recap, $com, $rel, $today)['agreements'], null);
foreach (finance_recap_months($today) as $m) { foreach (FINANCE_RECAP_PARTS as $p) { $recap->exec("INSERT INTO sync_jobs (month, part, status, synced_at) VALUES ('$m', '$p', 'done', datetime('now'))"); } }

for ($i = 1; $i <= 12; $i++) {
    $m = sprintf('2026-%02d', $i);
    $bill(1, $m, [['SAFE', 10, 100, 40], ['LOW', 5, 8, 10], ['FREE', 2, 0, 15], ['SKIP', 1, 0, 50, 'donotbill'], ['DISC', 1, -20, 0], ['FIXED', 1, $i < 12 ? 5 : 20, 10], ['NEW', 1, $i > 10 ? 5 : 20, 10], ['CATALOG', 1, 5, 0], ['ONEOFF', 1, 5, 30, 'billable', 0.0]]);
    $bill(2, $m, [['SAFE', 1, 100, 40]]);
    $work(2, $m, 1);
    $bill(5, $m, [['LOW', 1, 1, 100]]);
    $work(6, $m, 2);
}
$bill(1, '2025-03', [['SAFE', 100, 100, 40]]);          // last year: $6,000 profit in one bill
$bill(3, '2025-12', [['SAFE', 1, 1200, 200]]);          // billed once a year, in the last 12 full months
$bill(3, '2026-06', [['QTR', 1, 5, 9]]); $bill(3, '2026-03', [['QTR', 1, 5, 9]]); $bill(3, '2026-10', [['QTR', 1, 5, 9]]);
$bill(4, '2026-02', [['LOW', 10, 1, 100]]);             // left: in the totals, never on a list
$bill(2, '2026-09', [['OLD', 1, 5, 9]]); $bill(2, '2026-08', [['OLD', 1, 5, 9]]); $bill(2, '2026-07', [['OLD', 1, 5, 9]]); // no longer billed... within a quarter
$bill(2, '2026-12', [['BACK', 1, 5, 9]], 'creditmemo');
$bill(2, '2026-12', [['RETURN', -1, 9, 5]], 'standard', 'all');
$com->exec("INSERT INTO catalog_cache (catalog_id, identifier, description, cost) VALUES (1, 'catalog', 'From the catalog', 7), (2, 'LOW', 'Low item', 99)");

$h = client_finance_headlines_build($recap, $com, $rel, $today);
$acc = array_column($h['agreements']['accounts'], null, 'name');
check('accounts judged, best profit first; own, unbilled and departed companies left out', array_keys($acc), ['Good Co', 'Annual Co', 'Loss Co']);
// Loss Co: 11 months of $100 less $40 less one hour at $90, plus OLD's 3 x ($5 - $9)
check('losing account', [$acc['Loss Co']['loss'], $acc['Loss Co']['revenue'], $acc['Loss Co']['labor'], $acc['Loss Co']['other_cost'], $acc['Loss Co']['profit']], [true, 1115.0, 990.0, 467.0, -342.0]);
check('same losers and amounts as the Daily Digest', $acc['Loss Co']['profit'], -finance_recap_alerts($recap, 2, false, $today)['loss']['amount']);
check('billed once a year: last 12 months', [$acc['Annual Co']['revenue'], $acc['Annual Co']['loss']], [1215.0, false]);
check('change since the same months last year', [$acc['Good Co']['profit_before'], $acc['Loss Co']['profit_before']], [6000.0, null]);
$g = $h['agreements']['gauges'];
check('totals include departed accounts, not CodeBlue', [$g['last_year']['revenue'], $g['last_year']['margin']], [11200.0, 62.5]);
$sum = 0.0; foreach ([1, 2, 3, 4, 6] as $co) { $sum += finance_recap_build($recap, $co, $today)['actual']['ytd']['gross_profit']; }
check('total equals the customers\' own gauges added up', $g['ytd']['profit'], round($sum, 2));
check('time with no agreement billing', $h['agreements']['unbilled'], ['accounts' => 1, 'cost' => 2160.0]);

$b = $h['below_cost'];
$k = []; foreach ($b['rows'] as $r) { $k[$r['name'] . ' ' . $r['part']] = $r; }
ksort($k);
check('flagged lines: not fixed, credits, returns, discounts, one-offs, Do Not Bill or our own', array_keys($k), ['Annual Co QTR', 'Good Co CATALOG', 'Good Co FREE', 'Good Co LOW', 'Good Co NEW', 'Loss Co OLD']);
$low = $k['Good Co LOW'];
check('repeating error', [$low['repeat'], $low['streak'], $low['bills'], $low['since'], $low['loss'], $low['year_loss'], $low['unit_price'], $low['unit_cost'], $low['description']], [true, 12, 12, '2026-01', 10.0, 120.0, 8.0, 10.0, 'Low item']);
check('nothing charged', [$k['Good Co FREE']['no_price'], $k['Good Co FREE']['loss'], $low['no_price']], [true, 30.0, false]);
check('two bills is not a pattern yet', [$k['Good Co NEW']['repeat'], $k['Good Co NEW']['streak'], $k['Good Co NEW']['bills_below']], [false, 2, 2]);
check('no cost on the line: catalog cost, as Commissions does', [$k['Good Co CATALOG']['catalog_cost'], $k['Good Co CATALOG']['loss']], [true, 2.0]);
check('billed a few times a year', [$k['Annual Co QTR']['repeat'], $k['Annual Co QTR']['last_bill']], [true, '2026-10']);
check('discounts counted apart', $b['discounts'], ['lines' => 12, 'amount' => 240.0]);
check('stopped billing: gone after a quarter', in_array('OLD', array_column(client_finance_headlines_below_cost($recap, client_finance_headlines_customers($rel), [], '2027-01-15')['rows'], 'part'), true), false);
$jan = client_finance_headlines_agreements($recap, client_finance_headlines_customers($rel), '2027-01-15');
check('January: all of last year, nothing to compare with', [$jan['period'], $jan['can_compare'], $jan['accounts'][0]['profit_before']], ['all of 2026', false, null]);

$com->exec("INSERT INTO invoices (id, invoice_number, invoice_date, month, is_closed, company_id, company_name) VALUES (1, 'A1', '2026-11-03', '2026-11', 1, 1, 'Good Co'), (2, 'A2', '2026-11-04', '2026-11', 0, 1, 'Good Co'), (3, 'A3', '2026-10-04', '2026-10', 1, 1, 'Good Co');
    INSERT INTO invoice_lines (id, invoice_id, kind, item, price, cost, gp, commission, is_loss) VALUES (1, 1, 'product', 'Laptop', 900, 1000, -100, -45, 1), (2, 1, 'time', 'Labor', 90, 135, -45, 0, 1), (3, 1, 'agreement', 'Ok', 10, 5, 5, 1, 0), (4, 2, 'product', 'Open', 1, 2, -1, 0, 1), (5, 3, 'product', 'Older', 1, 2, -1, 0, 1);
    INSERT INTO line_commissions (line_id, invoice_id, rep_id, commission) VALUES (1, 1, 1, -30), (1, 1, 2, -15)");
$c = client_finance_headlines_commissions($com, $today);
check('Commissions: last month, closed, each line once', [$c['month'], $c['invoices'], count($c['rows']), $c['loss'], $c['cut'], $c['types']['hardware'], $c['types']['service'], $c['rows'][0]['item']], ['2026-11', 1, 2, 145.0, 45.0, ['lines' => 1, 'loss' => 100.0], ['lines' => 1, 'loss' => 45.0], 'Laptop']);

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit($fails ? 1 : 0);

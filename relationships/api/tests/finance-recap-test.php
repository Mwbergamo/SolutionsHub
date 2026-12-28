<?php
// CLI-only: php relationships/api/tests/finance-recap-test.php
//
// finance-recap-core.php against fake ConnectWise rows and an in-memory database: the sync (every company
// in one pull, replace by month, failures keep old rows), which row each time entry lands in, which month,
// costs, the Agreements section, and the arithmetic -- including Michael's Koalafi totals.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../finance-recap-core.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
    else echo "ok   $label\n";
}
$today = '2026-12-28';
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
finance_recap_migrate($pdo);

$te = static fn (int $id, string $start, string $status, string $bill, float $h, ?string $cost, ?int $agr = null, ?int $inv = null, int $co = 5): array => [
    'id' => $id, 'company' => ['id' => $co], 'timeStart' => $start, 'status' => $status, 'billableOption' => $bill, 'actualHours' => $h, 'hoursBilled' => $h, 'invoiceHours' => $h,
    'hourlyCost' => $cost, 'agreement' => $agr ? ['id' => $agr] : null, 'invoice' => $inv ? ['id' => $inv] : null, 'member' => ['name' => 'Eng'],
];
$cw = [
    '/time/entries' => [
        $te(1, '2026-12-02T15:00:00Z', 'BilledAgreement', 'Billable', 4, '50.00', 9),
        $te(2, '2026-12-03T15:00:00Z', 'ReadyToBill', 'Billable', 2, '50.00'),
        $te(3, '2026-12-04T15:00:00Z', 'Open', 'Billable', 1, '50.00'),
        $te(4, '2026-12-05T15:00:00Z', 'WrittenOff', 'DoNotBill', 3, '50.00'),     // non-billable, not written off
        $te(5, '2026-12-05T15:00:00Z', 'WrittenOff', 'Billable', 1.5, '50.00'),
        $te(6, '2026-11-20T15:00:00Z', 'Billed', 'Billable', 5, '60', null, 100),  // worked in Nov, invoiced in Dec
        $te(7, '2026-12-01T03:30:00Z', 'BilledAgreement', 'NoCharge', 1, null, 9), // 10:30 PM Nov 30 Eastern; no cost
        $te(8, '2026-12-06T15:00:00Z', 'Billed', 'Billable', 99, '50.00', null, null, 6), // another company
        ['id' => 9, 'company' => null, 'timeStart' => '2026-12-06T15:00:00Z'],    // internal time
    ],
    '/finance/invoices' => [
        ['id' => 103, 'date' => '2026-04-01T00:00:00Z', 'company' => ['id' => 5], 'type' => 'Agreement', 'applyToType' => 'Agreement', 'total' => 1120, 'subtotal' => 1120],
        ['id' => 104, 'date' => '2025-06-01T00:00:00Z', 'company' => ['id' => 5], 'type' => 'Agreement', 'applyToType' => 'Agreement', 'total' => 300, 'subtotal' => 300],
        ['id' => 100, 'date' => '2026-12-10T00:00:00Z', 'company' => ['id' => 5], 'type' => 'Standard', 'applyToType' => 'All', 'total' => 1060, 'salesTax' => 60, 'subtotal' => 1000, 'productTotal' => 400, 'expenseTotal' => 25],
        ['id' => 101, 'date' => '2026-12-01T00:00:00Z', 'company' => ['id' => 5], 'type' => 'Agreement', 'applyToType' => 'Agreement', 'total' => 500, 'productTotal' => 500],
        ['id' => 102, 'date' => '2025-12-31T00:00:00Z', 'company' => ['id' => 5], 'type' => 'CreditMemo', 'applyToType' => 'All', 'total' => -80],
    ],
    '/procurement/products' => [
        ['id' => 9, 'invoice' => ['id' => 103], 'quantity' => 8, 'price' => 140, 'cost' => 132, 'extCost' => 0, 'agreement' => ['id' => 9]], // one-off
        ['id' => 1, 'invoice' => ['id' => 100], 'quantity' => 2, 'price' => 200.004, 'cost' => 150.004, 'extCost' => 0], // rounded to the cent; extCost ignored
        ['id' => 2, 'invoice' => ['id' => 101], 'quantity' => 1, 'price' => 500, 'cost' => 420, 'agreement' => ['id' => 9]],
        ['id' => 4, 'invoice' => ['id' => 101], 'quantity' => 1, 'price' => 70, 'cost' => 10, 'billableOption' => 'DoNotBill', 'agreement' => ['id' => 9]],
        ['id' => 5, 'invoice' => ['id' => 100], 'quantity' => 1, 'price' => 0, 'cost' => 0, 'agreement' => ['id' => 9]],
        ['id' => 3, 'invoice' => ['id' => 101], 'quantity' => 1, 'cost' => 999, 'cancelledFlag' => true],
    ],
    '/expense/entries' => [['id' => 1, 'company' => ['id' => 5], 'date' => '2026-11-25T00:00:00Z', 'type' => ['id' => 1], 'amount' => 208, 'billAmount' => 150.8, 'status' => 'Billed', 'invoice' => ['id' => 100], 'agreement' => ['id' => 9]],
        ['id' => 2, 'company' => ['id' => 5], 'date' => '2026-12-09T00:00:00Z', 'type' => ['id' => 2], 'amount' => 40, 'agreementAmount' => 40, 'status' => 'BilledAgreement', 'agreement' => ['id' => 9]]],
    '/expense/types' => [['id' => 1, 'mileageFlag' => true], ['id' => 2, 'mileageFlag' => false]],
];
$down = false;
$list = function (string $path, string $cond) use (&$cw, &$down): array {
    if ($down) { throw new RuntimeException('CW down'); }
    if ($path === '/expense/types') { return $cw[$path]; }
    if ($path === '/procurement/products') {
        preg_match('/\((.*)\)/', $cond, $m);
        return array_values(array_filter($cw[$path], static fn ($p) => in_array((string) $p['invoice']['id'], explode(',', $m[1]), true)));
    }
    preg_match('/>=\[(.*?)\].*<\[(.*?)\]/', $cond, $m);
    return array_values(array_filter($cw[$path], static fn ($r) => ($d = $r['timeStart'] ?? $r['date']) >= $m[1] && $d < $m[2]));
};
$runAll = static function () use ($pdo, $list): array { do { $r = finance_recap_sync_step($pdo, $list); } while (!$r['done']); return $r; };

check('window: Oct 2024 to Dec 2026', [finance_recap_months($today)[0], count(finance_recap_months($today))], ['2024-10', 27]);
check('column labels', array_column(finance_recap_periods($today), 0), ['Dec 2026 MTD', 'Dec 2025 Total', '2026 YTD', '2025 Total']);
check('Eastern month start in UTC, across daylight time', [finance_recap_month_bounds('2026-12', true), finance_recap_month_bounds('2026-07', true)[0]], [['2026-12-01T05:00:00Z', '2027-01-01T05:00:00Z'], '2026-07-01T04:00:00Z']);
check('first sync queues every month', finance_recap_sync_start($pdo, false, $today), 81);
check('newest month first', finance_recap_sync_step($pdo, $list)['job']['month'], '2026-12');
$runAll();

$r = finance_recap_build($pdo, 5, $today);
$b = $r['billing']['mtd'];
check('hours by row', [$b['billed_hours'], $b['agreement_hours'], $b['wip_hours'], $b['unapproved_hours'], $b['non_billable_hours'], $b['written_off_hours'], $b['total_hours']], [0.0, 4.0, 2.0, 1.0, 3.0, 1.5, 11.5]);
check('billed hours sit in the month worked (Nov), not invoiced (Dec)', $r['billing']['ytd']['billed_hours'], 5.0);
check('late-night Nov 30 entry stays in November', $r['billing']['ytd']['non_billable_hours'], 4.0);
check('employee cost by work date: 11.5h x $50; Nov 5h x $60 only in YTD', [$b['employee_cost'], $r['billing']['ytd']['employee_cost']], [575.0, 875.0]);
check('products: rounded units, no Do Not Bill or cancelled; mileage in dollars', [$b['product_cost'], $b['expense_cost'], $b['billed_products'], $b['billed_expenses']], [720.0, 150.8, 900.0, 25.0]);
check('revenue before sales tax, gross profit and %', [$b['revenue'], $b['total_cost'], $b['gross_profit'], $b['margin']], [1500.0, 1445.8, 54.2, 3.61]);
check('agreement section: time + products on the agreement', $r['agreements']['mtd'], ['revenue' => 500.0, 'cost' => 670.0, 'gross_profit' => -170.0, 'margin' => -34.0]); // incl. the covered expense, not the invoiced one
check('one-off on an agreement invoice: in Billing, not in Agreements', [$r['billing']['ytd']['product_cost'], $r['agreements']['ytd']['revenue'], $r['agreements']['ytd']['cost']], [1776.0, 500.0, 670.0]);
check('flat-fee agreement with no lines uses the invoice subtotal', $r['agreements']['last_year']['revenue'], 300.0);
check('part-covered time counts its covered share', [finance_recap_agreement_share(['agreement_id' => 9, 'status' => 'readytobill', 'billable_option' => 'billable', 'wip_hours' => 4, 'agreement_hours' => 1]), finance_recap_agreement_share(['agreement_id' => null, 'status' => 'billed', 'billable_option' => 'billable', 'wip_hours' => 4, 'agreement_hours' => 1])], [0.25, 0.0]);
check('credit memo', [$r['billing']['last_year_month']['credit_memos'], $r['billing']['last_year']['total']], [-80.0, 220.0]);
check('no revenue: % is blank', $r['agreements']['last_year_month']['margin'], null);
check('missing employee cost is reported, not counted as $0', $r['missing_cost']['ytd'], ['entries' => 1, 'hours' => 1.0]);
check('other company', finance_recap_build($pdo, 6, $today)['billing']['mtd']['total_hours'], 99.0);
check('Koalafi margins', [finance_recap_margin(58837.33, 44915.88), finance_recap_margin(790106.32, 748241.93), finance_recap_margin(479337.16, 490555.71)], [23.66, 5.3, -2.34]);
check('diagnose covers every period', array_keys(finance_recap_diagnose($pdo, 5, $today)), ['mtd', 'last_year_month', 'ytd', 'last_year']);

check('nothing due right after a sync', finance_recap_sync_start($pdo, false, $today), 0);
$pdo->exec("UPDATE sync_jobs SET synced_at = datetime('now', '-1 day')");
check('next night: 3 recent months only', finance_recap_sync_start($pdo, false, $today), 9);
$down = true;
$s = $runAll();
check('ConnectWise down: failures recorded, last numbers kept', [$s['failed'], finance_recap_build($pdo, 5, $today)['billing']['mtd']['total_hours']], [9, 11.5]);
$down = false;
array_shift($cw['/time/entries']); // entry 1 deleted in ConnectWise
check('failed jobs are retried', finance_recap_sync_start($pdo, false, $today), 9);
$runAll();
check('deleted entry disappears', finance_recap_build($pdo, 5, $today)['billing']['mtd']['total_hours'], 7.5);

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit($fails ? 1 : 0);

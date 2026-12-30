<?php
/**
 * client-finance/api/headlines-core.php
 *
 * The numbers behind the Client Finance home screen (added 2026-12-30, per Michael: "treat the home screen
 * of Client Finance like a headlines board ... key profitable accounts, major losses in agreement
 * profitability, the loss features of commissions where cost/price are negative ... call out agreement
 * products and customers that have these errors every month").
 *
 * Nothing here calls ConnectWise. It reads what other apps already store:
 *   - Agreement profit: the Billing Recap's CORRECTED figures (relationships/api/finance-recap-core.php), so
 *     a customer shows the same profit here as on its Agreement Profit gauges, and an account is "losing
 *     money" by the same test as the Daily Digest email.
 *   - Agreement lines priced below cost: the Recap's stored invoice lines, by Commissions' loss rule (price
 *     billed minus cost is below zero; Do Not Bill lines ignored; a line with a price and no cost takes the
 *     catalog's). The Recap is used rather than Commissions' own lines because it covers every customer for
 *     every month and refreshes nightly; Commissions only holds the months somebody has synced.
 *   - Lines that lost money last month: Commissions' own saved lines, so the total matches Commissions.
 *
 * Not in the below-cost list, because they aren't a wrong price or cost: credit memos, returns (quantity
 * below zero), discount lines (price below zero; counted separately) and the one-off charges the Recap
 * leaves out of agreements.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../relationships/api/finance-recap-core.php';

const HEADLINES_LINE_MONTHS = 12;   // months of agreement invoices looked at, this month included
const HEADLINES_REPEAT_BILLS = 3;   // this many bills in a row below cost is a repeating error

/** [cw company id => ['name', 'annual', 'active']] -- active is the Daily Digest's own customer filter. */
function client_finance_headlines_customers(PDO $rel): array
{
    $out = [];
    foreach ($rel->query(
        "SELECT connectwise_id, name, billing_cadence,
                (COALESCE(cw_bucket, '') != 'excluded' AND COALESCE(is_duplicate_hidden, 0) = 0 AND COALESCE(is_prospect_only, 0) = 0) AS active
           FROM customers WHERE connectwise_id GLOB '[0-9]*' ORDER BY active"
    )->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $out[(int) $c['connectwise_id']] = ['name' => (string) $c['name'], 'annual' => $c['billing_cadence'] === 'annual', 'active' => (bool) $c['active']];
    }
    return $out;
}

/** CodeBlue's own company record holds internal time, never a loss. */
function client_finance_headlines_is_own(string $name): bool
{
    return stripos($name, 'CodeBlue Technology') === 0;
}

/** Part number => description and catalog cost, from the catalog items Commissions has looked up. */
function client_finance_headlines_catalog(PDO $com): array
{
    $out = [];
    foreach ($com->query("SELECT identifier, description, cost FROM catalog_cache WHERE COALESCE(identifier, '') != ''")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $out[strtoupper(trim((string) $c['identifier']))] = ['description' => (string) $c['description'], 'cost' => $c['cost'] === null ? null : (float) $c['cost']];
    }
    return $out;
}

/** Portfolio gauges, and every account's agreement profit with the lists taken from it. */
function client_finance_headlines_agreements(PDO $recap, array $customers, string $today): array
{
    $gauges = [];
    foreach (array_intersect_key(finance_recap_periods($today), array_flip(['mtd', 'ytd', 'last_year'])) as $key => [$label, $from, $to]) {
        $gauges[$key] = ['label' => $label, 'from' => $from, 'to' => $to, 'revenue' => 0.0, 'cost' => 0.0, 'labor' => 0.0];
    }
    $firstMonth = finance_recap_months($today)[0];
    $unbilled = ['accounts' => 0, 'cost' => 0.0];
    $rows = [];
    $ids = $recap->query("SELECT cw_company_id FROM invoices WHERE apply_to_type = 'agreement' UNION SELECT cw_company_id FROM time_entries WHERE agreement_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_map('intval', $ids) as $id) {
        $c = $customers[$id] ?? ['name' => 'Company #' . $id, 'annual' => false, 'active' => false];
        if (client_finance_headlines_is_own($c['name'])) {
            continue;
        }
        $byMonth = finance_recap_by_month($recap, $id, $today);
        foreach ($gauges as $key => $g) {
            $s = finance_recap_actual_between($byMonth, $g['from'], $g['to']);
            foreach ($s as $k => $v) {
                $gauges[$key][$k] += $v;
            }
            if ($key === 'ytd' && abs($s['revenue']) < 0.005 && $s['cost'] >= 0.005) {
                $unbilled['accounts']++;
                $unbilled['cost'] += $s['cost'];
            }
        }
        if (!$c['active']) {
            continue; // counts in the totals above, but it isn't an account to act on
        }
        $p = finance_recap_judged_period($c['annual'], $today);
        $s = finance_recap_actual_between($byMonth, $p['from'], $p['to']);
        if ($s['revenue'] < 0.005) {
            continue;
        }
        $yearBack = static fn (string $m): string => (new DateTimeImmutable($m . '-01'))->modify('-1 year')->format('Y-m');
        $before = $yearBack($p['from']) < $firstMonth ? null : finance_recap_actual_between($byMonth, $yearBack($p['from']), $yearBack($p['to']));
        $profit = $s['revenue'] - $s['cost'];
        $rows[] = [
            'id' => $id, 'name' => $c['name'], 'annual' => $c['annual'], 'loss' => finance_recap_is_loss($s),
            'revenue' => round($s['revenue'], 2), 'labor' => round($s['labor'], 2), 'other_cost' => round($s['cost'] - $s['labor'], 2) + 0.0,
            'profit' => round($profit, 2) + 0.0, 'margin' => finance_recap_margin($s['revenue'], $s['cost']),
            // Compared only when the account was billed in the same months a year earlier.
            'profit_before' => $before !== null && $before['revenue'] >= 0.005 ? round($before['revenue'] - $before['cost'], 2) + 0.0 : null,
        ];
    }
    foreach ($gauges as $key => $g) {
        $gauges[$key] = ['label' => $g['label'], 'revenue' => round($g['revenue'], 2), 'cost' => round($g['cost'], 2), 'profit' => round($g['revenue'] - $g['cost'], 2) + 0.0, 'margin' => finance_recap_margin($g['revenue'], $g['cost'])];
    }
    usort($rows, static fn (array $a, array $b): int => [$b['profit'], $a['name']] <=> [$a['profit'], $b['name']]);
    $regular = finance_recap_judged_period(false, $today);
    return [
        'gauges' => $gauges, 'accounts' => $rows, 'period' => $regular['label'],
        'can_compare' => (new DateTimeImmutable($regular['from'] . '-01'))->modify('-1 year')->format('Y-m') >= $firstMonth,
        'unbilled' => ['accounts' => $unbilled['accounts'], 'cost' => round($unbilled['cost'], 2)],
    ];
}

/**
 * Agreement lines whose latest bill was below cost, one row per customer and part number.
 * streak = bills in a row, counting back from the latest, with that part below cost for that customer. A
 * line that has been fixed, or is no longer billed, drops off by itself.
 */
function client_finance_headlines_below_cost(PDO $recap, array $customers, array $catalog, string $today): array
{
    $thisMonth = new DateTimeImmutable(substr($today, 0, 7) . '-01');
    $from = $thisMonth->modify('-' . (HEADLINES_LINE_MONTHS - 1) . ' months')->format('Y-m');
    $q = $recap->prepare(
        "SELECT i.cw_company_id, i.month, p.part, p.quantity, p.unit_price, p.unit_cost, p.ext_cost
           FROM products p JOIN invoices i ON i.id = p.invoice_id
          WHERE i.month >= :f AND (i.apply_to_type = 'agreement' OR p.agreement_id IS NOT NULL) AND i.type != 'creditmemo' AND p.billable_option != 'donotbill' AND p.quantity > 0"
    );
    $q->execute([':f' => $from]);
    $pairs = [];
    $discounts = ['lines' => 0, 'amount' => 0.0];
    while (($l = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
        $id = (int) $l['cw_company_id'];
        if (isset($customers[$id]) && client_finance_headlines_is_own($customers[$id]['name'])) {
            continue;
        }
        $qty = (float) $l['quantity'];
        $unitPrice = (float) $l['unit_price'];
        $unitCost = (float) $l['unit_cost'];
        if ($unitPrice < 0) {
            $discounts['lines']++;
            $discounts['amount'] += -$qty * $unitPrice;
            continue;
        }
        if (finance_recap_is_one_off($l)) {
            continue;
        }
        $part = (string) $l['part'];
        $fromCatalog = $unitCost == 0.0 && $unitPrice >= 0.00005 && ($catalog[$part]['cost'] ?? 0) > 0;
        if ($fromCatalog) {
            $unitCost = (float) $catalog[$part]['cost'];
        }
        $month = &$pairs[$id . '|' . $part][$l['month']];
        $month ??= ['loss' => 0.0, 'qty' => 0.0, 'price' => 0.0, 'cost' => 0.0, 'catalog' => false];
        $loss = round($qty * $unitCost, 2) - round($qty * $unitPrice, 2);
        if ($loss >= 0.005) { // only the losing lines: a good line elsewhere doesn't hide a bad one
            $month['loss'] += $loss;
            $month['qty'] += $qty;
            $month['price'] += $qty * $unitPrice;
            $month['cost'] += $qty * $unitCost;
            $month['catalog'] = $month['catalog'] || $fromCatalog;
        }
        unset($month);
    }

    $rows = [];
    foreach ($pairs as $key => $months) {
        krsort($months);
        $lastBill = array_key_first($months);
        $latest = $months[$lastBill];
        // Still billed? Monthly lines: this month or last. Lines billed a few times a year get a quarter.
        $grace = count($months) > 5 ? 1 : 3;
        if ($latest['loss'] < 0.005 || $lastBill < $thisMonth->modify("-$grace months")->format('Y-m')) {
            continue;
        }
        $streak = 0;
        $since = $lastBill;
        foreach ($months as $m => $v) {
            if ($v['loss'] < 0.005) {
                break;
            }
            $streak++;
            $since = $m;
        }
        [$id, $part] = explode('|', (string) $key, 2);
        $rows[] = [
            'id' => (int) $id, 'name' => $customers[(int) $id]['name'] ?? 'Company #' . $id,
            'part' => $part, 'description' => $catalog[$part]['description'] ?? '',
            'no_price' => $latest['price'] < 0.005,
            'forecast_labor' => in_array($part, FINANCE_RECAP_LABOR_PARTS, true),
            'catalog_cost' => $latest['catalog'],
            'qty' => round($latest['qty'], 2), 'unit_price' => round($latest['price'] / $latest['qty'], 2), 'unit_cost' => round($latest['cost'] / $latest['qty'], 2),
            'loss' => round($latest['loss'], 2), 'last_bill' => $lastBill,
            'streak' => $streak, 'bills' => count($months), 'bills_below' => count(array_filter($months, static fn (array $v): bool => $v['loss'] >= 0.005)),
            'since' => $since, 'year_loss' => round(array_sum(array_column($months, 'loss')), 2),
            'repeat' => $streak >= HEADLINES_REPEAT_BILLS,
        ];
    }
    usort($rows, static fn (array $a, array $b): int => [$b['loss'], $b['year_loss'], $a['name']] <=> [$a['loss'], $a['year_loss'], $b['name']]);
    return ['rows' => $rows, 'discounts' => ['lines' => $discounts['lines'], 'amount' => round($discounts['amount'], 2)], 'from' => $from];
}

/**
 * Last month's lines that lost money in Commissions: closed invoices, each line once however many people
 * are paid on it, house accounts included. `cut` is what those lines took off everyone's commission.
 */
function client_finance_headlines_commissions(PDO $com, string $today): array
{
    $month = (new DateTimeImmutable(substr($today, 0, 7) . '-01'))->modify('-1 month')->format('Y-m');
    $kind = "CASE WHEN l.kind = 'product' THEN 'hardware' WHEN l.kind = 'time' THEN 'service' ELSE 'agreement' END";
    $q = $com->prepare(
        "SELECT i.invoice_number, i.invoice_date, i.company_id, i.company_name, $kind AS type, l.item, l.ticket_summary, l.qty, l.hours, l.price, l.cost, l.gp, l.commission
           FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id
          WHERE i.is_closed = 1 AND i.month = :m AND l.is_loss = 1 ORDER BY l.gp, l.id"
    );
    $q->execute([':m' => $month]);
    $rows = [];
    $types = array_fill_keys(['agreement', 'hardware', 'service'], ['lines' => 0, 'loss' => 0.0]);
    $total = $cut = 0.0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $loss = -(float) $l['gp'];
        $types[$l['type']]['lines']++;
        $types[$l['type']]['loss'] = round($types[$l['type']]['loss'] + $loss, 2);
        $total += $loss;
        $cut += -(float) $l['commission'];
        $rows[] = [
            'invoice' => (string) $l['invoice_number'], 'date' => (string) $l['invoice_date'], 'id' => (int) $l['company_id'], 'name' => (string) $l['company_name'], 'type' => $l['type'],
            'item' => (string) $l['item'], 'ticket' => (string) $l['ticket_summary'], 'price' => (float) $l['price'], 'cost' => (float) $l['cost'], 'loss' => round($loss, 2),
        ];
    }
    $q = $com->prepare('SELECT COUNT(*) FROM invoices WHERE is_closed = 1 AND month = :m');
    $q->execute([':m' => $month]);
    $synced = $com->query("SELECT value FROM sync_state WHERE key = 'sync_finished_at'")->fetchColumn();
    return ['month' => $month, 'invoices' => (int) $q->fetchColumn(), 'synced_at' => $synced === false ? null : $synced, 'loss' => round($total, 2), 'cut' => round($cut, 2) + 0.0, 'types' => $types, 'rows' => $rows];
}

/** The whole board. */
function client_finance_headlines_build(PDO $recap, PDO $com, PDO $rel, ?string $today = null): array
{
    $today ??= finance_recap_today();
    $customers = client_finance_headlines_customers($rel);
    $sync = finance_recap_sync_status($recap);
    // Half a first sync would show made-up winners and losers.
    $ready = $sync['total'] > 0 && $sync['never_synced'] === 0;
    return [
        'today' => $today,
        'recap' => ['ready' => $ready, 'synced_at' => $sync['last_synced_at'], 'note' => finance_recap_alerts_blocked($recap)],
        'agreements' => $ready ? client_finance_headlines_agreements($recap, $customers, $today) : null,
        'below_cost' => $ready ? client_finance_headlines_below_cost($recap, $customers, client_finance_headlines_catalog($com), $today) : null,
        'commissions' => client_finance_headlines_commissions($com, $today),
    ];
}

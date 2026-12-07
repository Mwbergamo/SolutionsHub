<?php
/**
 * relationships/api/cross-sell-recs-core.php
 *
 * Cross-Sell Report -> Managed IT Services recommendations. Added 2026-12-07 per Michael: assess each
 * customer's agreements and advocate for the products they don't have yet. Rules, verbatim from him:
 *
 *   Customers with Workstations should have  SentinelOne, Automate Agent, Guardz, Veeam Desktop Backup, Duo for MFA
 *   Customers with Servers should have       SentinelOne, Automate Agent, Guardz, Veeam Backup, Duo for MFA
 *   Customers with Microsoft 365 licenses    Guardz, Cove Data Backup for 365
 *   Legacy CBT-MS-FM-FIREWALL and no PE- provided equipment  -> needs a Provided Firewall
 *   CBT-MS-AV-EDR on their agreement                         -> SentinelOne MDR
 *   AUTOMATE-AGENT and nothing else                          -> SentinelOne MDR
 *   CBT-MS-PM (anything)                                     -> PeopleFirst membership
 *   90-16005-V or 90-16003-V and no CBT-MS-TM-PHONE          -> Managed Care on their phones
 *
 * Inputs (all already synced locally -- nothing here calls ConnectWise or Sherweb live):
 *   - customer_services: every active agreement addition, with its part number (product_identifier,
 *     added 2026-12-07 -- NULL until the agreement sync next runs) and description (product_label).
 *   - sherweb_subscriptions (via sherweb_customers.customer_id): Microsoft licenses with quantity > 0.
 *
 * How "has workstations / servers / Microsoft 365" and "already has <product>" are recognised lives
 * in relationships_cross_sell_rec_signals() / relationships_cross_sell_rec_products() below: part
 * numbers where we know them, plus description keywords. Adjust those tables if a product is being
 * missed or mis-matched.
 *
 * Who is assessed: active accounts only (cw_bucket 'active', same as the rest of the Cross-Sell
 * Report), in the rep's territories. PeopleFirst members are skipped -- their package already bundles
 * these products and they get a quarterly visit instead of cross-sell (see is_peoplefirst).
 *
 * Reps can mark any single recommendation "Not a fit" (cross_sell_rec_status) or take a customer off
 * the list (cross_sell_rec_removed); both are reversible and both show in the export.
 */

declare(strict_types=1);

require_once __DIR__ . '/_util.php';
require_once __DIR__ . '/territory-access.php';

/** Recommendation keys -> display label, in the order they're shown. */
function relationships_cross_sell_rec_labels(): array
{
    return [
        'sentinelone-mdr' => 'SentinelOne MDR',
        'sentinelone' => 'SentinelOne',
        'automate' => 'Automate Agent',
        'guardz' => 'Guardz',
        'veeam-desktop' => 'Veeam Desktop Backup',
        'veeam-server' => 'Veeam Server Backup',
        'duo' => 'Duo MFA',
        'cove-365' => 'Cove Data Backup for Microsoft 365',
        'provided-firewall' => 'Provided Firewall',
        'peoplefirst' => 'PeopleFirst Membership',
        'phone-managed-care' => 'Managed Care for Phones',
    ];
}

/**
 * "Already has it" tests, per product: exact part numbers, part-number prefixes, and description
 * patterns (matched against "part number + description", case-insensitive).
 */
function relationships_cross_sell_rec_products(): array
{
    return [
        'sentinelone' => ['ids' => ['SENT-ONE-CTRL'], 'prefixes' => ['SENT-ONE'], 're' => '/sentinel\s*one|sentinelone/i'],
        'sentinelone-mdr' => ['ids' => [], 'prefixes' => [], 're' => '/sentinel\s*one.*\bmdr\b|\bmdr\b.*sentinel/i'],
        'automate' => ['ids' => ['AUTOMATE-AGENT'], 'prefixes' => ['AUTOMATE'], 're' => '/\bautomate\b|remote (access|monitoring) agent|\brmm\b/i'],
        'guardz' => ['ids' => [], 'prefixes' => ['GUARDZ'], 're' => '/guardz/i'],
        'veeam-desktop' => ['ids' => ['CBT-DTBK'], 'prefixes' => [], 're' => '/veeam.*(desktop|workstation|endpoint|laptop)|(desktop|workstation|endpoint).*veeam/i'],
        // "Veeam Backup" for servers: any Veeam line that isn't specifically a desktop/workstation one.
        'veeam-server' => ['ids' => ['CBT-SRBK'], 'prefixes' => [], 're' => '/^(?!.*(desktop|workstation|endpoint|laptop)).*veeam/i'],
        'duo' => ['ids' => ['DUO-MFA'], 'prefixes' => ['DUO-'], 're' => '/\bduo\b/i'],
        'cove-365' => ['ids' => ['COVE-BACKUP-365'], 'prefixes' => ['COVE-'], 're' => '/\bcove\b|(365|m365|office ?365|microsoft ?365).{0,30}backup|backup.{0,30}(365|m365)/i'],
        'phone-managed-care' => ['ids' => ['CBT-MS-TM-PHONE'], 'prefixes' => [], 're' => '/managed care.{0,20}phone|phone.{0,20}managed care/i'],
        'provided-equipment' => ['ids' => [], 'prefixes' => ['PE-'], 're' => null],
    ];
}

/** "Has workstations / servers / Microsoft 365" tests on agreement lines (same shape as above). */
function relationships_cross_sell_rec_signals(): array
{
    return [
        'workstations' => ['ids' => ['CBT-MS-TM-WORKSTATION', 'CBT-MS-AV-BASIC-WORKSTATION', 'CBT-DOB', 'CBT-DTBK'], 'prefixes' => [], 're' => '/\b(workstations?|desktops?|laptops?|pcs?)\b/i'],
        'servers' => ['ids' => ['CBT-MS-SERVER', 'CBT-MS-TM-SERVER', 'CBT-SOB', 'CBT-SRBK'], 'prefixes' => [], 're' => '/\bservers?\b/i'],
        'm365' => ['ids' => ['CBT-MS-MAINT', 'CBT-365OB'], 'prefixes' => [], 're' => '/microsoft ?365|office ?365|\bm365\b|\bo365\b|exchange online|business (basic|standard|premium)/i'],
    ];
}

/** True if any line matches the test (exact id, id prefix, or description pattern). */
function relationships_cross_sell_rec_match(array $lines, array $test): bool
{
    foreach ($lines as $l) {
        $id = strtoupper(trim((string) ($l['product_identifier'] ?? '')));
        if ($id !== '') {
            if (in_array($id, array_map('strtoupper', $test['ids']), true)) {
                return true;
            }
            foreach ($test['prefixes'] as $p) {
                if (str_starts_with($id, strtoupper($p))) {
                    return true;
                }
            }
        }
        if (!empty($test['re']) && preg_match($test['re'], $id . ' ' . (string) ($l['product_label'] ?? '')) === 1) {
            return true;
        }
    }
    return false;
}

function relationships_cross_sell_rec_has_id(array $lines, array $ids, bool $prefix = false): bool
{
    foreach ($lines as $l) {
        $id = strtoupper(trim((string) ($l['product_identifier'] ?? '')));
        if ($id === '') {
            continue;
        }
        foreach ($ids as $want) {
            $want = strtoupper($want);
            if ($prefix ? str_starts_with($id, $want) : $id === $want) {
                return true;
            }
        }
    }
    return false;
}

/**
 * One customer's recommendations from their agreement lines. $lines: every customer_services row
 * (any pillar); $hasSherweb365: Microsoft licenses on their Sherweb account.
 * Returns [ 'signals' => [...], 'recs' => [ key => ['type' => 'missing'|'upgrade', 'reasons' => [...]] ] ].
 */
function relationships_cross_sell_rec_evaluate(array $lines, bool $hasSherweb365): array
{
    $products = relationships_cross_sell_rec_products();
    $signalTests = relationships_cross_sell_rec_signals();
    $itLines = array_values(array_filter($lines, static fn (array $l): bool => ($l['pillar_id'] ?? '') === 'it'));

    $signals = [
        'workstations' => relationships_cross_sell_rec_match($itLines, $signalTests['workstations']),
        'servers' => relationships_cross_sell_rec_match($itLines, $signalTests['servers']),
        'm365' => $hasSherweb365 || relationships_cross_sell_rec_match($lines, $signalTests['m365']),
    ];
    $has = static fn (string $product): bool => relationships_cross_sell_rec_match($lines, $products[$product]);

    $recs = [];
    $add = static function (string $key, string $type, string $reason) use (&$recs): void {
        if (!isset($recs[$key])) {
            $recs[$key] = ['type' => $type, 'reasons' => []];
        }
        if ($type === 'upgrade') {
            $recs[$key]['type'] = 'upgrade';
        }
        if (!in_array($reason, $recs[$key]['reasons'], true)) {
            $recs[$key]['reasons'][] = $reason;
        }
    };

    if ($signals['workstations']) {
        foreach (['sentinelone', 'automate', 'guardz', 'veeam-desktop', 'duo'] as $p) {
            if (!$has($p)) {
                $add($p, 'missing', 'Has workstations');
            }
        }
    }
    if ($signals['servers']) {
        foreach (['sentinelone', 'automate', 'guardz', 'veeam-server', 'duo'] as $p) {
            if (!$has($p)) {
                $add($p, 'missing', 'Has servers');
            }
        }
    }
    if ($signals['m365']) {
        foreach (['guardz', 'cove-365'] as $p) {
            if (!$has($p)) {
                $add($p, 'missing', 'Has Microsoft 365 licenses');
            }
        }
    }
    if (relationships_cross_sell_rec_has_id($lines, ['CBT-MS-FM-FIREWALL']) && !$has('provided-equipment')) {
        $add('provided-firewall', 'upgrade', 'Legacy managed firewall (CBT-MS-FM-FIREWALL) and no provided equipment');
    }
    if (relationships_cross_sell_rec_has_id($lines, ['CBT-MS-AV-EDR']) && !$has('sentinelone-mdr')) {
        $add('sentinelone-mdr', 'upgrade', 'Has legacy EDR (CBT-MS-AV-EDR)');
    }
    $itIds = array_values(array_unique(array_filter(array_map(static fn (array $l): string => strtoupper(trim((string) ($l['product_identifier'] ?? ''))), $itLines))));
    if ($itIds === ['AUTOMATE-AGENT'] && !$has('sentinelone-mdr')) {
        $add('sentinelone-mdr', 'upgrade', 'Only an Automate Agent on their agreement');
    }
    if (relationships_cross_sell_rec_has_id($lines, ['CBT-MS-PM'], true)) {
        $add('peoplefirst', 'upgrade', 'Has patch management (CBT-MS-PM)');
    }
    if (relationships_cross_sell_rec_has_id($lines, ['90-16005-V', '90-16003-V']) && !$has('phone-managed-care')) {
        $add('phone-managed-care', 'upgrade', 'Has phones (90-16005-V / 90-16003-V) without CBT-MS-TM-PHONE');
    }
    // SentinelOne MDR covers SentinelOne: show one recommendation, with both sets of reasons.
    if (isset($recs['sentinelone-mdr'], $recs['sentinelone'])) {
        foreach ($recs['sentinelone']['reasons'] as $r) {
            $recs['sentinelone-mdr']['reasons'][] = $r;
        }
        unset($recs['sentinelone']);
    }
    $order = array_keys(relationships_cross_sell_rec_labels());
    uksort($recs, static fn (string $a, string $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));
    return ['signals' => $signals, 'recs' => $recs];
}

/**
 * Every assessed customer with at least one recommendation (open or marked Not a fit), most open
 * recommendations first. Removed customers are included with 'removed' set, so the page can show
 * them separately and the export can list them.
 */
function relationships_cross_sell_recommendations(PDO $pdo, ?array $allowedTerritories): array
{
    $tf = $allowedTerritories === null ? ['sql' => '', 'params' => []] : relationships_territory_filter_sql($allowedTerritories, 'customers');
    $stmt = $pdo->prepare(
        "SELECT id, name, territory_name FROM customers
         WHERE cw_bucket = 'active' AND COALESCE(is_duplicate_hidden, 0) = 0 AND COALESCE(is_peoplefirst, 0) = 0 {$tf['sql']}
         ORDER BY name"
    );
    $stmt->execute($tf['params']);
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$customers) {
        return [];
    }

    $lines = [];
    foreach ($pdo->query('SELECT customer_id, pillar_id, service_id, product_label, product_identifier, qty FROM customer_services') as $l) {
        $lines[(int) $l['customer_id']][] = $l;
    }
    $sherweb365 = [];
    try {
        foreach ($pdo->query('SELECT DISTINCT c.customer_id FROM sherweb_subscriptions s JOIN sherweb_customers c ON c.sherweb_id = s.sherweb_customer_id
                              WHERE s.is_microsoft = 1 AND s.quantity > 0 AND c.customer_id IS NOT NULL') as $r) {
            $sherweb365[(int) $r['customer_id']] = true;
        }
    } catch (Throwable $e) {
        // Sherweb tables missing on a very old database -- just no Sherweb signal.
    }
    $status = [];
    foreach ($pdo->query('SELECT customer_id, rec_key, status, note, set_by_name, set_at FROM cross_sell_rec_status') as $r) {
        $status[(int) $r['customer_id']][$r['rec_key']] = $r;
    }
    $removed = [];
    foreach ($pdo->query('SELECT customer_id, note, removed_by_name, removed_at FROM cross_sell_rec_removed') as $r) {
        $removed[(int) $r['customer_id']] = $r;
    }

    $labels = relationships_cross_sell_rec_labels();
    $out = [];
    foreach ($customers as $c) {
        $cid = (int) $c['id'];
        $eval = relationships_cross_sell_rec_evaluate($lines[$cid] ?? [], isset($sherweb365[$cid]));
        if (!$eval['recs']) {
            continue;
        }
        $recs = [];
        $open = 0;
        foreach ($eval['recs'] as $key => $r) {
            $st = $status[$cid][$key] ?? null;
            $notFit = $st !== null && $st['status'] === 'not_fit';
            $open += $notFit ? 0 : 1;
            $recs[] = [
                'key' => $key, 'label' => $labels[$key] ?? $key, 'type' => $r['type'], 'reasons' => $r['reasons'],
                'not_fit' => $notFit, 'note' => $st['note'] ?? null, 'set_by_name' => $st['set_by_name'] ?? null, 'set_at' => $st['set_at'] ?? null,
            ];
        }
        $rm = $removed[$cid] ?? null;
        $out[] = [
            'customer_id' => $cid, 'customer_name' => $c['name'], 'territory' => $c['territory_name'],
            'signals' => $eval['signals'], 'recs' => $recs, 'open_count' => $open,
            'removed' => $rm === null ? null : ['note' => $rm['note'], 'by' => $rm['removed_by_name'], 'at' => $rm['removed_at']],
        ];
    }
    usort($out, static fn (array $a, array $b): int => ($b['open_count'] <=> $a['open_count']) ?: strcasecmp($a['customer_name'], $b['customer_name']));
    return $out;
}

/** CSV (opens in Excel): one row per customer x recommendation, with status. */
function relationships_cross_sell_recs_csv(array $customers): string
{
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads accents/dashes correctly
    fputcsv($fh, ['Customer', 'Territory', 'Has Workstations', 'Has Servers', 'Has Microsoft 365', 'Recommendation', 'Type', 'Why',
        'Status', 'Not a Fit Note', 'Marked By', 'Marked On', 'Customer Removed From List', 'Removed Note', 'Removed By', 'Removed On']);
    $yn = static fn (bool $b): string => $b ? 'Yes' : 'No';
    foreach ($customers as $c) {
        foreach ($c['recs'] as $r) {
            $status = $c['removed'] !== null ? 'Customer removed' : ($r['not_fit'] ? 'Not a fit' : 'Open');
            fputcsv($fh, [
                $c['customer_name'], (string) $c['territory'],
                $yn($c['signals']['workstations']), $yn($c['signals']['servers']), $yn($c['signals']['m365']),
                $r['label'], $r['type'] === 'upgrade' ? 'Opportunity' : 'Missing product', implode('; ', $r['reasons']),
                $status, (string) $r['note'], (string) $r['set_by_name'], (string) $r['set_at'],
                $yn($c['removed'] !== null), (string) ($c['removed']['note'] ?? ''), (string) ($c['removed']['by'] ?? ''), (string) ($c['removed']['at'] ?? ''),
            ]);
        }
    }
    rewind($fh);
    $csv = (string) stream_get_contents($fh);
    fclose($fh);
    return $csv;
}

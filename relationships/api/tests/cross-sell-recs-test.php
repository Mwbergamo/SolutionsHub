<?php
// CLI-only: php relationships/api/tests/cross-sell-recs-test.php
//
// Covers the 2026-12-07 Managed IT recommendation rules (cross-sell-recs-core.php): one case per
// rule Michael gave, the SentinelOne / SentinelOne MDR merge, Not a fit / removed state, territory
// scoping, PeopleFirst skip, and the CSV export.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../cross-sell-recs-core.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
    else echo "ok   $label\n";
}
function L(string $id, string $label = '', string $pillar = 'it'): array { return ['pillar_id' => $pillar, 'product_identifier' => $id, 'product_label' => $label]; }
function keys(array $eval): array { return array_keys($eval['recs']); }

// Workstations -> SentinelOne, Automate, Guardz, Veeam Desktop, Duo (minus what they already have)
$e = relationships_cross_sell_rec_evaluate([L('CBT-MS-TM-WORKSTATION', 'Managed Care - Workstation'), L('AUTOMATE-AGENT', 'Automate Agent'), L('DUO-MFA', 'Duo MFA')], false);
check('workstations: missing products', keys($e), ['sentinelone', 'guardz', 'veeam-desktop']);
check('workstations: reason', $e['recs']['guardz']['reasons'], ['Has workstations']);

// Servers -> ... Veeam (server) Backup
$e = relationships_cross_sell_rec_evaluate([L('CBT-MS-SERVER', 'Managed Care - Server'), L('SENT-ONE-CTRL', 'SentinelOne Control'), L('VEEAM-X', 'Veeam Backup & Replication')], false);
check('servers: generic Veeam counts as server backup', keys($e), ['automate', 'guardz', 'duo']);

// Microsoft 365 (from Sherweb) -> Guardz, Cove
$e = relationships_cross_sell_rec_evaluate([], true);
check('m365 from Sherweb', keys($e), ['guardz', 'cove-365']);
$e = relationships_cross_sell_rec_evaluate([L('M365-BP', 'Microsoft 365 Business Premium'), L('COVE-BACKUP-365', 'Cove Data Backup for M365')], false);
check('m365 from agreement, already has Cove', keys($e), ['guardz']);

// Guardz reasons merge across signals
$e = relationships_cross_sell_rec_evaluate([L('CBT-MS-TM-WORKSTATION', 'Workstation')], true);
check('guardz carries both reasons', $e['recs']['guardz']['reasons'], ['Has workstations', 'Has Microsoft 365 licenses']);

// Legacy firewall
$e = relationships_cross_sell_rec_evaluate([L('CBT-MS-FM-FIREWALL', 'Firewall Management')], false);
check('legacy firewall, no PE- -> provided firewall', isset($e['recs']['provided-firewall']), true);
$e = relationships_cross_sell_rec_evaluate([L('CBT-MS-FM-FIREWALL'), L('PE-T125', 'Provided Firewall')], false);
check('legacy firewall + PE- -> no rec', isset($e['recs']['provided-firewall']), false);

// CBT-MS-AV-EDR -> SentinelOne MDR, merged with a plain SentinelOne gap
$e = relationships_cross_sell_rec_evaluate([L('CBT-MS-AV-EDR', 'Endpoint Detection & Response'), L('CBT-MS-TM-WORKSTATION', 'Workstation')], false);
check('EDR -> MDR, SentinelOne folded in', [isset($e['recs']['sentinelone-mdr']), isset($e['recs']['sentinelone']), $e['recs']['sentinelone-mdr']['type']], [true, false, 'upgrade']);
check('MDR reasons include both', $e['recs']['sentinelone-mdr']['reasons'], ['Has legacy EDR (CBT-MS-AV-EDR)', 'Has workstations']);

// AUTOMATE-AGENT and nothing else
$e = relationships_cross_sell_rec_evaluate([L('AUTOMATE-AGENT', 'Automate Agent'), L('AUTOMATE-AGENT', 'Automate Agent')], false);
check('only Automate Agent -> MDR', keys($e), ['sentinelone-mdr']);
$e = relationships_cross_sell_rec_evaluate([L('AUTOMATE-AGENT'), L('CBT-MS-BACKUP', 'Backup')], false);
check('Automate + something else -> no MDR from that rule', isset($e['recs']['sentinelone-mdr']), false);

// CBT-MS-PM*
$e = relationships_cross_sell_rec_evaluate([L('CBT-MS-PM-WS', 'Patch Management')], false);
check('CBT-MS-PM anything -> PeopleFirst', keys($e), ['peoplefirst']);

// Phones
$e = relationships_cross_sell_rec_evaluate([L('90-16005-V', 'Zultys phone', 'voip')], false);
check('phones without CBT-MS-TM-PHONE -> managed care', keys($e), ['phone-managed-care']);
$e = relationships_cross_sell_rec_evaluate([L('90-16003-V', 'Zultys phone', 'voip'), L('CBT-MS-TM-PHONE', 'Managed Care - Phone')], false);
check('phones with CBT-MS-TM-PHONE -> nothing', keys($e), []);

// Nothing on file -> nothing
check('no data -> no recs', keys(relationships_cross_sell_rec_evaluate([], false)), []);

// ---------------------------------------------------------------- list, status, removed, scope
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
relationships_migrate($pdo);
$pdo->exec('DELETE FROM customer_services'); $pdo->exec('DELETE FROM customers');
$pdo->exec("INSERT INTO customers (id, name, is_mock, cw_bucket, territory_name, is_peoplefirst) VALUES
  (1, 'Acme', 0, 'active', 'North', 0), (2, 'Bravo', 0, 'active', 'South', 0), (3, 'Prospect Co', 0, 'prospect', 'North', 0), (4, 'PF Member', 0, 'active', 'North', 1)");
$ins = $pdo->prepare("INSERT INTO customer_services (customer_id, pillar_id, pillar_name, service_id, service_name, product_label, product_identifier, source) VALUES (:c, :p, 'x', 'managed-it', 'x', :l, :i, 'connectwise')");
foreach ([[1, 'it', 'Workstation', 'CBT-MS-TM-WORKSTATION'], [2, 'it', 'Patch', 'CBT-MS-PM'], [3, 'it', 'Workstation', 'CBT-MS-TM-WORKSTATION'], [4, 'it', 'Workstation', 'CBT-MS-TM-WORKSTATION']] as [$c, $p, $l, $i]) {
    $ins->execute([':c' => $c, ':p' => $p, ':l' => $l, ':i' => $i]);
}
$pdo->exec("INSERT INTO cross_sell_rec_status (customer_id, rec_key, status, note, set_by_name) VALUES (1, 'duo', 'not_fit', 'Uses Okta', 'Rep A')");
$pdo->exec("INSERT INTO cross_sell_rec_removed (customer_id, note, removed_by_name) VALUES (2, 'Moving to in-house IT', 'Rep A')");

$all = relationships_cross_sell_recommendations($pdo, null);
check('active, non-PeopleFirst only', array_column($all, 'customer_name'), ['Acme', 'Bravo']);
$acme = $all[0];
$duo = array_values(array_filter($acme['recs'], fn ($r) => $r['key'] === 'duo'))[0];
check('Not a fit kept with note, open count excludes it', [$duo['not_fit'], $duo['note'], $acme['open_count'], count($acme['recs'])], [true, 'Uses Okta', 4, 5]);
check('removed customer flagged', [$all[1]['removed']['note'], $all[1]['removed']['by']], ['Moving to in-house IT', 'Rep A']);
check('territory scoping', array_column(relationships_cross_sell_recommendations($pdo, ['South']), 'customer_name'), ['Bravo']);

$csv = relationships_cross_sell_recs_csv($all);
$rows = array_map('str_getcsv', array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', $csv))));
check('csv: header + 6 rows', count($rows), 7);
check('csv: not-a-fit row', in_array(['Acme', 'North', 'Yes', 'No', 'No', 'Duo MFA', 'Missing product', 'Has workstations', 'Not a fit', 'Uses Okta', 'Rep A'], array_map(fn ($r) => array_slice($r, 0, 11), $rows), true), true);
check('csv: removed customer status', array_slice($rows[6], 8, 1), ['Customer removed']);

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit($fails ? 1 : 0);

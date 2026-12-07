<?php
// CLI-only: php relationships/api/tests/cw-members-test.php
//
// Covers the 2026-12-07 to-do assignee list (cw-members-core.php) against fake ConnectWise member
// rows and an in-memory database: who is kept (active, @codebluetechnology.com, not API members),
// merging with the fixed 7-name roster, assignability, email lookup, and keeping the last good
// list when ConnectWise fails or returns nobody.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../cw-members-core.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
    else echo "ok   $label\n";
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
relationships_migrate($pdo);

$members = [
    ['id' => 10, 'identifier' => 'APatel', 'firstName' => 'Anita', 'lastName' => 'Patel', 'officeEmail' => 'APatel@codebluetechnology.com', 'licenseClass' => 'F', 'inactiveFlag' => false],
    ['id' => 11, 'identifier' => 'zbrown', 'firstName' => 'Zach', 'lastName' => ' Brown ', 'officeEmail' => 'zbrown@codebluetechnology.com', 'licenseClass' => 'F', 'inactiveFlag' => false],
    ['id' => 12, 'identifier' => 'MBergamo', 'firstName' => 'michael', 'lastName' => 'bergamo', 'officeEmail' => 'mbergamo@codebluetechnology.com', 'licenseClass' => 'F', 'inactiveFlag' => false], // already on the fixed roster
    ['id' => 13, 'identifier' => 'APIMember', 'firstName' => 'Clyde', 'lastName' => 'Integration', 'officeEmail' => 'api@codebluetechnology.com', 'licenseClass' => 'A', 'inactiveFlag' => false],
    ['id' => 14, 'identifier' => 'gone', 'firstName' => 'Former', 'lastName' => 'Employee', 'officeEmail' => 'former@codebluetechnology.com', 'licenseClass' => 'F', 'inactiveFlag' => true],
    ['id' => 15, 'identifier' => 'vendor', 'firstName' => 'Vendor', 'lastName' => 'Tech', 'officeEmail' => 'tech@vendor.com', 'licenseClass' => 'F', 'inactiveFlag' => false],
];
$calls = 0;
$fetch = function () use (&$members, &$calls) { $calls++; return $members; };

check('sync keeps active CodeBlue people only', relationships_cw_members_sync($pdo, $fetch), 3);
$all = relationships_todo_assignees($pdo);
check('assignees: fixed 7 + 2 new, A to Z, no duplicate Michael', [count($all), $all[0], in_array('Zach Brown', $all, true), in_array('michael bergamo', $all, true)], [9, 'Anita Patel', true, false]);
check('assignees: no API / inactive / vendor', [in_array('Clyde Integration', $all, true), in_array('Former Employee', $all, true), in_array('Vendor Tech', $all, true)], [false, false, false]);
check('assignable: fixed roster', relationships_todo_is_assignable($pdo, 'Casey Mayes'), true);
check('assignable: ConnectWise member', relationships_todo_is_assignable($pdo, 'Anita Patel'), true);
check('not assignable: unknown / inactive', [relationships_todo_is_assignable($pdo, 'Nobody Here'), relationships_todo_is_assignable($pdo, 'Former Employee')], [false, false]);
check('member email by name', relationships_cw_member_email_by_name($pdo, 'Anita Patel'), 'APatel@codebluetechnology.com');

// ConnectWise returns nobody -> keep the last good list
$members = [];
try { relationships_cw_members_sync($pdo, $fetch); $threw = false; } catch (RuntimeException $e) { $threw = true; }
check('empty answer throws and keeps list', [$threw, count(relationships_todo_assignees($pdo))], [true, 9]);

// refresh_if_stale: fresh cache -> no call; stale -> one call; failure never throws
$pdo->exec("UPDATE cw_sync_meta SET value = '" . time() . "' WHERE key = 'cw_members_synced_at'");
$calls = 0;
relationships_cw_members_refresh_if_stale($pdo, $fetch);
check('fresh cache: no ConnectWise call', $calls, 0);
$pdo->exec("UPDATE cw_sync_meta SET value = '" . (time() - 13 * 3600) . "' WHERE key = 'cw_members_synced_at'");
relationships_cw_members_refresh_if_stale($pdo, function () { throw new RuntimeException('CW down'); });
check('stale + ConnectWise down: no throw, list kept', count(relationships_todo_assignees($pdo)), 9);
$calls = 0;
relationships_cw_members_refresh_if_stale($pdo, $fetch);
check('after a failure, waits before retrying', $calls, 0);

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit($fails ? 1 : 0);

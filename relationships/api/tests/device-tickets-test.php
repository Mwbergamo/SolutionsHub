<?php
// CLI-only: php relationships/api/tests/device-tickets-test.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../device-tickets-core.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
    else echo "ok   $label\n";
}
$late = new DateTimeImmutable('2026-12-30T03:30:00Z'); // still Dec 29 in Richmond
check('removal subject, Eastern date', device_ticket_subject('remove', 'DESKTOP-0V665SB', $late), 'Device Removal - DESKTOP-0V665SB - Requested 12/29/2026');
check('check-in subject', device_ticket_subject('checkin', 'DESKTOP-0V665SB', $late), 'Requires Attention - DESKTOP-0V665SB - Please contact customer');
check('longest subject fits ConnectWise (100)', mb_strlen(device_ticket_subject('checkin', str_repeat('X', 50))) <= 100, true);
$p = device_ticket_payload('checkin', 6216, ['name' => "LAVOIE-AIO\n", 'os' => 'Windows 11 Pro', 'serial' => '', 'status' => 'Offline'], 44, DEVICE_TICKET_CHECKIN_TEXT, false, 'Jake Bradshaw', $late);
check('payload', $p, [
    'summary' => 'Requires Attention - LAVOIE-AIO - Please contact customer', 'recordType' => 'ServiceTicket', 'board' => ['id' => 1], 'status' => ['id' => 16], 'company' => ['id' => 6216],
    'initialInternalAnalysis' => "Opened from Clyde by Jake Bradshaw.\nComputer: LAVOIE-AIO\nOS: Windows 11 Pro\nAutomate status: Offline",
    'automaticEmailContactFlag' => false, 'contact' => ['id' => 44], 'initialDescription' => DEVICE_TICKET_CHECKIN_TEXT,
]);
$p = device_ticket_payload('remove', 6216, ['name' => 'PC-1'], null, '', true, 'Jake', $late);
check('no contact: nobody to email, no empty fields', [$p['automaticEmailContactFlag'], isset($p['contact']), isset($p['initialDescription'])], [false, false, false]);
$open = array_map(static fn (int $i, string $s): array => ['id' => $i, 'summary' => $s, 'status' => ['name' => 'New']], [1, 2, 3, 4], ['Device Removal - PC-1 - Requested 12/1/2026', 'Device Removal - PC-10 - Requested 12/1/2026', 'pc-1 is slow', 'NEWPC-1-B broken']);
check('existing tickets match the whole name', array_column(device_ticket_existing($open, 'PC-1'), 'id'), [1, 3]);
$both = [['summary' => device_ticket_subject('remove', 'FRONT - DESK', $late)], ['summary' => device_ticket_subject('checkin', 'PC-10', $late)], ['summary' => 'PC-1 is slow'], ['summary' => 'Device Removal question']];
check('icons: only tickets with our subjects', device_ticket_requests($both), [['computer' => 'FRONT - DESK', 'type' => 'remove'], ['computer' => 'PC-10', 'type' => 'checkin']]);
check('error: ConnectWise reason shown', device_ticket_error('ConnectWise request returned HTTP 400 after 1 attempt(s) for https://x — {"code":"InvalidObject","message":"ticket object is invalid","errors":[{"message":"Type is required."}]}'), 'ConnectWise did not accept the ticket: ticket object is invalid Type is required.');
check('error: no answer warns about a second ticket', str_contains(device_ticket_error('ConnectWise request failed (cURL error 28) after 1 attempt(s)'), 'opened twice'), true);
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit($fails ? 1 : 0);

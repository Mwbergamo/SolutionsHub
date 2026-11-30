<?php
// CLI-only: php relationships/api/tests/meeting-invites-test.php
//
// Covers the 2026-11-30 meeting-invite feature: attendee/time validation,
// the Graph event payload, the create/update/cancel orchestration
// (against a stubbed Graph client -- no network), "a failed Outlook call
// never blocks the local save", the schema migration, and the Sunday-to-
// Saturday week boundary behind the "Meetings Set This Week" gauge.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../_util.php';
require __DIR__ . '/../meetings-core.php';
require_once __DIR__ . '/../../../mail/graph-calendar.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
    else echo "ok   $label\n";
}

/** Runs $code in a child php process (relationships_respond() exit()s) and returns [http-ish body JSON, raw]. */
function child(string $code): array {
    $file = tempnam(sys_get_temp_dir(), 'mi');
    file_put_contents($file, "<?php\nrequire '" . __DIR__ . "/../_util.php';\nrequire '" . __DIR__ . "/../meetings-core.php';\n" . $code);
    $out = (string) shell_exec('php ' . escapeshellarg($file) . ' 2>&1');
    unlink($file);
    $j = json_decode($out, true);
    return [is_array($j) ? $j : null, $out];
}

// ---------------------------------------------------------------- attendee parsing
[$j] = child(<<<'PHP'
echo json_encode(relationships_meeting_invite_parse_attendees(
    [' Pat@Ext.com ', ['email' => 'bob@codebluetechnology.com', 'name' => 'Bob B'], 'pat@ext.com', 'ME@codebluetechnology.com', ''],
    'me@codebluetechnology.com'));
PHP);
check('attendees: dedupe + drop organizer + lowercase', array_column($j ?? [], 'email'), ['pat@ext.com', 'bob@codebluetechnology.com']);
check('attendees: internal flag by domain', array_column($j ?? [], 'internal'), [false, true]);
check('attendees: name kept', $j[1]['name'] ?? null, 'Bob B');
[$j] = child("echo json_encode(relationships_meeting_invite_parse_attendees(null, 'a@b.com'));");
check('attendees: null -> empty', $j, []);
[$j] = child("relationships_meeting_invite_parse_attendees(['not-an-email'], 'a@b.com');");
check('attendees: invalid email -> 400 with address', [$j['ok'] ?? null, str_contains($j['error'] ?? '', 'not-an-email')], [false, true]);
[$j] = child("relationships_meeting_invite_parse_attendees('x@y.com', 'a@b.com');");
check('attendees: non-list -> 400', $j['ok'] ?? null, false);
[$j] = child('$l = []; for ($i = 0; $i < 51; $i++) { $l[] = "u$i@x.com"; } relationships_meeting_invite_parse_attendees($l, "a@b.com");');
check('attendees: 51 -> 400', [$j['ok'] ?? null, str_contains($j['error'] ?? '', 'Too many')], [false, true]);

// ---------------------------------------------------------------- time validation
[$j] = child("echo json_encode(relationships_meeting_invite_times('2099-03-04', '09:00', '09:45'));");
check('times: valid', [$j['start_local'] ?? null, $j['end_local'] ?? null, $j['is_past'] ?? null], ['2099-03-04T09:00:00', '2099-03-04T09:45:00', false]);
[$j] = child("echo json_encode(relationships_meeting_invite_times('2020-03-04', '09:00', '09:45'));");
check('times: past detected', $j['is_past'] ?? null, true);
[$j] = child("relationships_meeting_invite_times('2099-03-04', '10:00', '10:00');");
check('times: end == start -> 400', [$j['ok'] ?? null, $j['error'] ?? null], [false, 'The end time must be after the start time.']);
[$j] = child("relationships_meeting_invite_times('2099-03-04', '10:00', '09:00');");
check('times: end < start -> 400', $j['ok'] ?? null, false);
[$j] = child("relationships_meeting_invite_times('2099-03-04', '10:00', '');");
check('times: missing end -> 400', str_contains($j['error'] ?? '', 'start time and an end time'), true);
[$j] = child("relationships_meeting_invite_times('2099-02-30', '10:00', '11:00');");
check('times: impossible date (Feb 30) -> 400', [$j['ok'] ?? null, $j['error'] ?? null], [false, 'Invalid meeting date.']);
[$j] = child("relationships_meeting_invite_times('2099-03-04', '25:00', '26:00');");
check('times: bad clock -> 400', $j['ok'] ?? null, false);

// ---------------------------------------------------------------- Graph payload
$p = GraphCalendar::buildEventPayload('Services review', "Agenda\nline 2", '2099-03-04T09:00:00', '2099-03-04T09:45:00', [
    ['email' => 'pat@ext.com', 'name' => null], ['email' => 'bob@codebluetechnology.com', 'name' => 'Bob B'],
]);
check('payload: subject/body', [$p['subject'], $p['body']], ['Services review', ['contentType' => 'Text', 'content' => "Agenda\nline 2"]]);
check('payload: eastern windows tz', [$p['start'], $p['end']], [
    ['dateTime' => '2099-03-04T09:00:00', 'timeZone' => 'Eastern Standard Time'],
    ['dateTime' => '2099-03-04T09:45:00', 'timeZone' => 'Eastern Standard Time'],
]);
check('payload: attendees required, name only when present', $p['attendees'], [
    ['emailAddress' => ['address' => 'pat@ext.com'], 'type' => 'required'],
    ['emailAddress' => ['address' => 'bob@codebluetechnology.com', 'name' => 'Bob B'], 'type' => 'required'],
]);

// ---------------------------------------------------------------- stub Graph client
class StubCalendar extends GraphCalendar {
    public array $calls = [];
    public ?string $failWith = null;
    public function __construct() {}
    public function createEvent(string $organizerUpn, array $payload, string $transactionId): array {
        $this->calls[] = ['create', $organizerUpn, $transactionId, count($payload['attendees'])];
        if ($this->failWith) throw new GraphCalendarException($this->failWith);
        return ['id' => 'EVT-' . $transactionId];
    }
    public function updateEvent(string $organizerUpn, string $eventId, array $payload): void {
        $this->calls[] = ['update', $organizerUpn, $eventId, count($payload['attendees'])];
        if ($this->failWith) throw new GraphCalendarException($this->failWith);
    }
    public function cancelEvent(string $organizerUpn, string $eventId, string $comment, bool $hasAttendees): void {
        $this->calls[] = ['cancel', $organizerUpn, $eventId, $hasAttendees];
        if ($this->failWith) throw new GraphCalendarException($this->failWith);
    }
}

// ---------------------------------------------------------------- schema
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
relationships_migrate($pdo);
relationships_migrate($pdo); // idempotent -- every request re-runs it
$cols = array_column($pdo->query('PRAGMA table_info(customer_meetings)')->fetchAll(PDO::FETCH_ASSOC), 'name');
foreach (['meeting_end_time', 'outlook_event_id', 'outlook_organizer_email', 'outlook_status', 'outlook_error', 'cancelled_at', 'cancelled_by_name'] as $c) {
    check("schema: customer_meetings.$c", in_array($c, $cols, true), true);
}
check('schema: meeting_attendees exists', (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE name = 'meeting_attendees'")->fetchColumn(), true);

$pdo->exec("INSERT INTO crc_users (id, name, email, password_hash) VALUES (7, 'Rep One', 'rep.one@codebluetechnology.com', 'x')");
$pdo->exec("INSERT INTO customers (id, connectwise_id, name, territory_name) VALUES (1, 'MOCK-1', 'Acme', 'Richmond')");
$user = ['id' => 7, 'name' => 'Rep One', 'email' => 'rep.one@codebluetechnology.com'];
$att = [['email' => 'pat@ext.com', 'name' => null, 'internal' => false], ['email' => 'bob@codebluetechnology.com', 'name' => 'Bob', 'internal' => true]];
$future = ['start_local' => '2099-03-04T09:00:00', 'end_local' => '2099-03-04T09:45:00', 'is_past' => false];
$past = ['start_local' => '2020-03-04T09:00:00', 'end_local' => '2020-03-04T09:45:00', 'is_past' => true];
$mk = function () use ($pdo): int {
    $pdo->exec("INSERT INTO customer_meetings (customer_id, subject, meeting_date, logged_by_name) VALUES (1, 's', '2099-03-04', 'Rep One')");
    return (int) $pdo->lastInsertId();
};
$row = fn (int $id) => $pdo->query("SELECT outlook_status, outlook_error, outlook_event_id, outlook_organizer_email FROM customer_meetings WHERE id = $id")->fetch(PDO::FETCH_ASSOC);

// create: success -> event on the REP's calendar, organizer remembered, idempotent txn id
$id = $mk(); $cal = new StubCalendar();
relationships_meeting_invite_create_event($pdo, $user, $id, 'Subj', 'Body', $future, $att, $cal);
check('create: sent as the signed-in rep, 2 attendees, txn id', $cal->calls, [['create', 'rep.one@codebluetechnology.com', "hub-meeting-$id", 2]]);
check('create: row recorded', $row($id), ['outlook_status' => 'pushed', 'outlook_error' => null, 'outlook_event_id' => "EVT-hub-meeting-$id", 'outlook_organizer_email' => 'rep.one@codebluetechnology.com']);

// create: Graph failure -> recorded, nothing thrown
$id2 = $mk(); $cal = new StubCalendar(); $cal->failWith = 'createEvent failed (403): Access is denied';
relationships_meeting_invite_create_event($pdo, $user, $id2, 'Subj', 'Body', $future, $att, $cal);
check('create: Graph failure recorded, no event id', $row($id2), ['outlook_status' => 'error', 'outlook_error' => 'createEvent failed (403): Access is denied', 'outlook_event_id' => null, 'outlook_organizer_email' => null]);

// create: past -> logged only, Graph never called
$id3 = $mk(); $cal = new StubCalendar();
relationships_meeting_invite_create_event($pdo, $user, $id3, 'Subj', 'Body', $past, [], $cal);
check('create: past meeting never touches Graph', [$cal->calls, $row($id3)['outlook_status']], [[], 'skipped']);

// create: no mail-config.php on this box -> error recorded (local save unaffected)
$id4 = $mk();
relationships_meeting_invite_create_event($pdo, $user, $id4, 'Subj', 'Body', $future, []);
check('create: mail not configured -> error recorded', [$row($id4)['outlook_status'], str_contains((string) $row($id4)['outlook_error'], 'not configured')], ['error', true]);

// create: user without an email
$id5 = $mk(); $cal = new StubCalendar();
relationships_meeting_invite_create_event($pdo, ['id' => 7, 'name' => 'X', 'email' => ''], $id5, 'S', 'B', $future, [], $cal);
check('create: rep with no email -> error, Graph untouched', [$cal->calls, $row($id5)['outlook_status']], [[], 'error']);

// update: existing event -> PATCH on the ORIGINAL organizer's calendar, even if another rep edits
$cal = new StubCalendar(); $other = ['id' => 9, 'name' => 'Other Rep', 'email' => 'other@codebluetechnology.com'];
relationships_meeting_invite_update_event($pdo, $other, $id, "EVT-hub-meeting-$id", 'rep.one@codebluetechnology.com', 'New', 'B', $future, $att, $cal);
check('update: patches organizer\'s calendar, not the editor\'s', $cal->calls, [['update', 'rep.one@codebluetechnology.com', "EVT-hub-meeting-$id", 2]]);
// update: no event yet -> creates one
$cal = new StubCalendar();
relationships_meeting_invite_update_event($pdo, $user, $id2, null, null, 'New', 'B', $future, $att, $cal);
check('update: no existing event -> creates one', [$cal->calls[0][0] ?? null, $row($id2)['outlook_status']], ['create', 'pushed']);
// update: past meeting with an event -> untouched
$cal = new StubCalendar();
relationships_meeting_invite_update_event($pdo, $user, $id, "EVT-hub-meeting-$id", 'rep.one@codebluetechnology.com', 'New', 'B', $past, [], $cal);
check('update: past meeting stays local, status unchanged', [$cal->calls, $row($id)['outlook_status']], [[], 'pushed']);
// update: Graph failure
$cal = new StubCalendar(); $cal->failWith = 'updateEvent failed (404): gone';
relationships_meeting_invite_update_event($pdo, $user, $id, "EVT-hub-meeting-$id", 'rep.one@codebluetechnology.com', 'New', 'B', $future, $att, $cal);
check('update: Graph failure recorded', [$row($id)['outlook_status'], $row($id)['outlook_error']], ['error', 'updateEvent failed (404): gone']);

// cancel
$cal = new StubCalendar();
$r = relationships_meeting_invite_cancel_event($pdo, $id, "EVT-hub-meeting-$id", 'rep.one@codebluetechnology.com', true, 'Other Rep', $cal);
check('cancel: with attendees -> cancel call to organizer mailbox', [$cal->calls, $r['status'], $row($id)['outlook_status']], [[['cancel', 'rep.one@codebluetechnology.com', "EVT-hub-meeting-$id", true]], 'cancelled', 'cancelled']);
$cal = new StubCalendar();
$r = relationships_meeting_invite_cancel_event($pdo, $id3, null, null, false, 'Rep One', $cal);
check('cancel: no event -> skipped, Graph untouched', [$cal->calls, $r['status']], [[], 'skipped']);
$cal = new StubCalendar(); $cal->failWith = 'cancelEvent failed (403): denied';
$r = relationships_meeting_invite_cancel_event($pdo, $id2, 'EVT-x', 'rep.one@codebluetechnology.com', false, 'Rep One', $cal);
check('cancel: Graph failure surfaced, not swallowed', [$r['status'], $r['error'], $row($id2)['outlook_status']], ['error', 'cancelEvent failed (403): denied', 'error']);

// attendees round trip + replace
relationships_meeting_invite_save_attendees($pdo, $id, $att);
relationships_meeting_invite_save_attendees($pdo, $id, [$att[0]]);
check('attendees: save replaces, read back', relationships_meeting_invite_attendees_for($pdo, [$id, $id2]), [$id => [$att[0]]]);
$pdo->exec("DELETE FROM customer_meetings WHERE id = $id");
check('attendees: cascade-deleted with the meeting', (int) $pdo->query('SELECT COUNT(*) FROM meeting_attendees')->fetchColumn(), 0);

// ---------------------------------------------------------------- relationships_meetings_create end to end
$allowed = null; // unrestricted
$res = relationships_meetings_create($pdo, $user, $allowed, [
    'customer_id' => 1, 'subject' => 'Plain log', 'meeting_date' => '2026-11-01', 'notes' => 'n',
]);
check('create(): legacy call (no send_invite) unchanged', [$res['meeting']['meeting_end_time'], $res['meeting']['attendees'], $res['meeting']['outlook']['status']], [null, [], null]);

$res = relationships_meetings_create($pdo, $user, $allowed, [
    'customer_id' => 1, 'subject' => 'Review', 'meeting_date' => '2099-03-04', 'notes' => 'Body text',
    'send_invite' => true, 'meeting_time' => '09:00', 'meeting_end_time' => '09:45',
    'attendees' => ['pat@ext.com', 'bob@codebluetechnology.com'],
]);
$m = $res['meeting'];
check('create(): saved locally even though Outlook failed (no mail config here)', [$m['subject'], $m['meeting_time'], $m['meeting_end_time'], count($m['attendees']), $m['outlook']['status']], ['Review', '09:00', '09:45', 2, 'error']);
check('create(): attendee internal flags', array_column($m['attendees'], 'internal'), [false, true]);
check('create(): outlook.has_event false when no event', $m['outlook']['has_event'], false);

$res = relationships_meetings_create($pdo, $user, $allowed, [
    'customer_id' => 1, 'subject' => 'Logged after the fact', 'meeting_date' => '2020-03-04',
    'send_invite' => true, 'meeting_time' => '09:00', 'meeting_end_time' => '09:45',
]);
check('create(): past meeting, no attendees -> logged only', $res['meeting']['outlook']['status'], 'skipped');

[$j] = child(<<<'PHP'
$pdo = new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); relationships_migrate($pdo);
$pdo->exec("INSERT INTO customers (id, connectwise_id, name, territory_name) VALUES (1, 'MOCK-1', 'Acme', 'R')");
relationships_meetings_create($pdo, ['id' => 1, 'name' => 'A', 'email' => 'a@codebluetechnology.com'], null, [
    'customer_id' => 1, 'subject' => 'x', 'meeting_date' => '2020-03-04', 'send_invite' => true,
    'meeting_time' => '09:00', 'meeting_end_time' => '09:45', 'attendees' => ['p@ext.com']]);
PHP);
check('create(): attendees on a past meeting -> 400', [$j['ok'] ?? null, str_contains($j['error'] ?? '', 'starts in the past')], [false, true]);

// ---------------------------------------------------------------- Sunday-Saturday week bounds (dashboard.php)
// dashboard.php runs endpoint code at include time, so lift the one function out of it.
$src = file_get_contents(__DIR__ . '/../dashboard.php');
if (!preg_match('/function relationships_sunday_week_bounds_utc\(.*?\r?\n\}\r?\n/s', $src, $mm)) { echo "FAIL could not extract week-bounds function\n"; exit(1); }
eval($mm[0]);
$est = new DateTimeZone('America/New_York');
$b = fn (string $when) => relationships_sunday_week_bounds_utc(new DateTimeImmutable($when, $est));
// Week of Sun 2026-11-29 .. Sat 2026-12-05 (EST = UTC-5)
check('week: Monday morning', $b('2026-11-30 09:21'), ['2026-11-29 05:00:00', '2026-12-06 05:00:00']);
check('week: Sunday 00:00 is the first instant of the week', $b('2026-11-29 00:00:00'), ['2026-11-29 05:00:00', '2026-12-06 05:00:00']);
check('week: Saturday 23:59:59 is still the same week', $b('2026-12-05 23:59:59'), ['2026-11-29 05:00:00', '2026-12-06 05:00:00']);
check('week: next Sunday 00:00 rolls to the next week', $b('2026-12-06 00:00:00'), ['2026-12-06 05:00:00', '2026-12-13 05:00:00']);
// DST: Sun 2026-03-08 is spring-forward day (EST->EDT at 2am). Week start is still midnight EST (05:00Z);
// the week's end is next Sunday midnight, which is EDT (04:00Z).
check('week: spring-forward week bounds', $b('2026-03-10 12:00'), ['2026-03-08 05:00:00', '2026-03-15 04:00:00']);
check('week: no-arg call works', count(relationships_sunday_week_bounds_utc()), 2);

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);

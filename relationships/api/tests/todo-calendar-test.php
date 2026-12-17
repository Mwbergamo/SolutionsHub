<?php
// CLI-only: php relationships/api/tests/todo-calendar-test.php
//
// Covers the 2026-12-17 "Add to Outlook" to-do button (todo-calendar-core.php) against a fake
// calendar (no network) and a throwaway in-memory database: both to-do kinds, the event's text and
// times, adding again moves the same event, a move that fails (deleted in Outlook) makes a new one,
// per-rep rows, and the input checks.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../todo-calendar-core.php';
require_once __DIR__ . '/../../../mail/graph-calendar.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
    else echo "ok   $label\n";
}

class FakeCalendar
{
    public array $calls = [];
    public bool $failUpdate = false;
    private int $n = 0;
    public function createEvent(string $upn, array $payload, string $txn): array
    {
        $this->calls[] = ['create', $upn, $payload, $txn];
        return ['id' => 'ev' . (++$this->n)];
    }
    public function updateEvent(string $upn, string $eventId, array $payload): void
    {
        $this->calls[] = ['update', $upn, $eventId, $payload];
        if ($this->failUpdate) {
            throw new GraphCalendarException('updateEvent failed (404): The specified object was not found in the store.');
        }
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
relationships_migrate($pdo);
relationships_migrate($pdo); // idempotent
$pdo->exec('DELETE FROM customers');
$pdo->exec("INSERT INTO customers (id, name, is_mock, connectwise_id, territory_name) VALUES (1, 'Northgate Builders', 0, '101', 'North')");
$pdo->exec("INSERT INTO general_todos (id, customer_id, description, assigned_to_name, created_by_name, due_date) VALUES (5, 1, 'Send revised firewall quote', 'Jake Bradshaw', 'x', '2026-12-11')");
$pdo->exec("INSERT INTO general_todos (id, customer_id, description, assigned_to_name, created_by_name, completed_at) VALUES (6, 1, 'Done one', 'Jake Bradshaw', 'x', '2026-12-10')");
$pdo->exec("INSERT INTO customer_meetings (id, customer_id, subject, meeting_date, logged_by_name) VALUES (3, 1, 'Phone needs meeting', '2026-12-21', 'Walter Drew')");
$pdo->exec("INSERT INTO meeting_tasks (id, meeting_id, customer_id, description, assigned_to_name, created_by_name) VALUES (9, 3, 1, 'Finish call questionnaire', 'Jake Bradshaw', 'x')");

$cal = new FakeCalendar();

// General to-do
$todo = relationships_todo_cal_load($pdo, 'general', 5);
check('loads a general to-do with its customer', [$todo['customer_name'], $todo['territory_name'], $todo['meeting_subject']], ['Northgate Builders', 'North', null]);
$ev = relationships_todo_cal_add($pdo, 'JBradshaw@codebluetechnology.com', $todo, 'general', '2026-12-18', '09:00', 30, $cal);
check('returns the block', $ev, ['source' => 'general', 'todo_id' => 5, 'start_local' => '2026-12-18T09:00:00', 'end_local' => '2026-12-18T09:30:00']);
[$kind, $upn, $payload, $txn] = $cal->calls[0];
check('creates on the rep\'s own calendar', [$kind, $upn], ['create', 'jbradshaw@codebluetechnology.com']);
check('subject', $payload['subject'], 'To-Do: Send revised firewall quote (Northgate Builders)');
check('Eastern times', [$payload['start'], $payload['end']], [
    ['dateTime' => '2026-12-18T09:00:00', 'timeZone' => 'Eastern Standard Time'],
    ['dateTime' => '2026-12-18T09:30:00', 'timeZone' => 'Eastern Standard Time'],
]);
check('no attendees', $payload['attendees'], []);
check('reminder on', [$payload['isReminderOn'], $payload['reminderMinutesBeforeStart']], [true, 15]);
check('body has customer, due date and link', [
    str_contains($payload['body']['content'], 'Customer: Northgate Builders'),
    str_contains($payload['body']['content'], 'Due: 2026-12-11'),
    str_contains($payload['body']['content'], 'https://portal.codebluetechnology.com/relationships/?cw_company=101'),
], [true, true, true]);
check('transaction id names the to-do', str_starts_with($txn, 'hub-todo-general-5-'), true);

// Adding again moves the same event
$ev = relationships_todo_cal_add($pdo, 'jbradshaw@codebluetechnology.com', $todo, 'general', '2026-12-18', '13:30', 60, $cal);
check('second add updates the same event', [$cal->calls[1][0], $cal->calls[1][2]], ['update', 'ev1']);
check('moved times', [$ev['start_local'], $ev['end_local']], ['2026-12-18T13:30:00', '2026-12-18T14:30:00']);
check('still one row', (int) $pdo->query('SELECT COUNT(*) FROM todo_calendar_events')->fetchColumn(), 1);

// Deleted in Outlook -> move fails -> new event
$cal->failUpdate = true;
relationships_todo_cal_add($pdo, 'jbradshaw@codebluetechnology.com', $todo, 'general', '2026-12-19', '08:00', 15, $cal);
check('failed move creates a new event', [$cal->calls[2][0], $cal->calls[3][0]], ['update', 'create']);
check('row points at the new event', $pdo->query('SELECT event_id FROM todo_calendar_events')->fetchColumn(), 'ev2');
$cal->failUpdate = false;

// Meeting to-do, different rep -> own row
$mt = relationships_todo_cal_load($pdo, 'meeting', 9);
check('meeting to-do carries its meeting', $mt['meeting_subject'], 'Phone needs meeting');
relationships_todo_cal_add($pdo, 'wdrew@codebluetechnology.com', $mt, 'meeting', '2026-12-21', '13:00', 45, $cal);
$last = end($cal->calls);
check('meeting body names the meeting', str_contains($last[2]['body']['content'], 'From meeting: Phone needs meeting'), true);
check('status is per rep', [
    count(relationships_todo_cal_status($pdo, 'JBRADSHAW@codebluetechnology.com')),
    relationships_todo_cal_status($pdo, 'wdrew@codebluetechnology.com'),
], [1, [['source' => 'meeting', 'todo_id' => 9, 'start_local' => '2026-12-21T13:00:00', 'end_local' => '2026-12-21T13:45:00']]]);

// Input checks
$err = static function (callable $f): ?string {
    try { $f(); return null; } catch (RelationshipsTodoCalendarError $e) { return $e->getMessage(); }
};
check('done to-do refused', $err(fn () => relationships_todo_cal_add($pdo, 'a@b.com', relationships_todo_cal_load($pdo, 'general', 6), 'general', '2026-12-18', '09:00', 30, $cal)), 'This to-do is already done.');
check('bad time refused', $err(fn () => relationships_todo_cal_add($pdo, 'a@b.com', $todo, 'general', '2026-12-18', '9am', 30, $cal)), 'Pick a day and a start time.');
check('bad length refused', $err(fn () => relationships_todo_cal_add($pdo, 'a@b.com', $todo, 'general', '2026-12-18', '09:00', 20, $cal)), 'Pick a length of 15, 30, 45, 60, 90 or 120 minutes.');
check('impossible date refused', $err(fn () => relationships_todo_cal_add($pdo, 'a@b.com', $todo, 'general', '2026-02-30', '09:00', 30, $cal)), 'That date isn’t valid.');
check('no email refused', $err(fn () => relationships_todo_cal_add($pdo, '', $todo, 'general', '2026-12-18', '09:00', 30, $cal)), 'Your account has no email address, so there’s no calendar to add this to.');
check('bad source refused', $err(fn () => relationships_todo_cal_load($pdo, 'other', 5)), 'source must be "general" or "meeting".');
check('missing to-do', relationships_todo_cal_load($pdo, 'meeting', 999), null);
check('late block crosses midnight cleanly', relationships_todo_cal_times('2026-12-31', '23:30', 60), ['start_local' => '2026-12-31T23:30:00', 'end_local' => '2027-01-01T00:30:00']);

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);

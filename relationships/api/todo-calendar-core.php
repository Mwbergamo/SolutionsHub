<?php
/**
 * relationships/api/todo-calendar-core.php
 *
 * "Add to Outlook" for a to-do -- added 2026-12-17 per Michael: "a quick
 * button on each To-Do that allows the rep to add that item to their
 * outlook calendar."
 *
 * The rep picks a day, a start time and a length; this puts a block on THE
 * SIGNED-IN REP'S OWN calendar (POST /users/{rep}/events) with the to-do,
 * the customer, the meeting it came from and a link back to the customer.
 * No attendees, so nobody else is notified. Works for both kinds of to-do:
 * customer-card to-dos (general_todos, source 'general') and meeting
 * to-dos (meeting_tasks, source 'meeting').
 *
 * Uses the same GraphCalendar client and app permission as meeting invites
 * (mail/graph-calendar.php, Calendars.ReadWrite -- already granted for
 * those), so there is no new Entra setup.
 *
 * One row per (to-do, rep) in todo_calendar_events: adding the same to-do
 * again MOVES the existing event instead of creating a second one. If the
 * rep deleted the event in Outlook, the move fails and a new one is
 * created. Completing or removing the to-do leaves the event alone -- it's
 * the rep's calendar.
 */

declare(strict_types=1);

require_once __DIR__ . '/_util.php';

const RELATIONSHIPS_TODO_CAL_DURATIONS = [15, 30, 45, 60, 90, 120];
const RELATIONSHIPS_TODO_CAL_PORTAL_URL = 'https://portal.codebluetechnology.com/relationships/';

class RelationshipsTodoCalendarError extends RuntimeException
{
    public int $httpStatus = 400;

    public function __construct(string $message, int $httpStatus = 400)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }
}

/** The to-do plus its customer (and meeting subject, for a meeting to-do), or null. */
function relationships_todo_cal_load(PDO $pdo, string $source, int $id): ?array
{
    if ($source === 'general') {
        $stmt = $pdo->prepare(
            'SELECT t.id, t.description, t.assigned_to_name, t.due_date, t.completed_at, t.removed_at,
                    c.id AS customer_id, c.name AS customer_name, c.connectwise_id, c.territory_name, NULL AS meeting_subject
               FROM general_todos t JOIN customers c ON c.id = t.customer_id WHERE t.id = :id'
        );
    } elseif ($source === 'meeting') {
        $stmt = $pdo->prepare(
            'SELECT t.id, t.description, t.assigned_to_name, t.due_date, t.completed_at, NULL AS removed_at,
                    c.id AS customer_id, c.name AS customer_name, c.connectwise_id, c.territory_name, m.subject AS meeting_subject
               FROM meeting_tasks t JOIN customers c ON c.id = t.customer_id JOIN customer_meetings m ON m.id = t.meeting_id WHERE t.id = :id'
        );
    } else {
        throw new RelationshipsTodoCalendarError('source must be "general" or "meeting".');
    }
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Checks the picked day/time/length and returns local Eastern wall-clock start/end
 * ("YYYY-MM-DDTHH:MM:SS"), the form GraphCalendar::buildEventPayload() takes.
 */
function relationships_todo_cal_times(string $date, string $start, int $minutes): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start)) {
        throw new RelationshipsTodoCalendarError('Pick a day and a start time.');
    }
    if (!in_array($minutes, RELATIONSHIPS_TODO_CAL_DURATIONS, true)) {
        throw new RelationshipsTodoCalendarError('Pick a length of 15, 30, 45, 60, 90 or 120 minutes.');
    }
    $tz = new DateTimeZone('America/New_York');
    $startDt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $date . ' ' . $start, $tz);
    if ($startDt === false || $startDt->format('Y-m-d H:i') !== $date . ' ' . $start) {
        throw new RelationshipsTodoCalendarError('That date isn’t valid.');
    }
    $endDt = $startDt->modify('+' . $minutes . ' minutes');
    return ['start_local' => $startDt->format('Y-m-d\TH:i:s'), 'end_local' => $endDt->format('Y-m-d\TH:i:s')];
}

/** Subject and plain-text body for the calendar block. */
function relationships_todo_cal_event_text(array $todo): array
{
    $subject = 'To-Do: ' . trim((string) $todo['description']);
    if (mb_strlen($subject) > 200) {
        $subject = mb_substr($subject, 0, 197) . '…';
    }
    $subject .= ' (' . $todo['customer_name'] . ')';

    $cw = trim((string) ($todo['connectwise_id'] ?? ''));
    $link = RELATIONSHIPS_TODO_CAL_PORTAL_URL . ($cw !== '' && ctype_digit($cw) ? '?cw_company=' . rawurlencode($cw) : '');
    $lines = [
        'To-Do: ' . $todo['description'],
        'Customer: ' . $todo['customer_name'],
    ];
    if (!empty($todo['meeting_subject'])) {
        $lines[] = 'From meeting: ' . $todo['meeting_subject'];
    }
    $lines[] = 'Assigned to: ' . $todo['assigned_to_name'];
    if (!empty($todo['due_date'])) {
        $lines[] = 'Due: ' . substr((string) $todo['due_date'], 0, 10);
    }
    $lines[] = '';
    $lines[] = 'Open in Relationships: ' . $link;
    $lines[] = 'Check it off there when it’s done.';
    return ['subject' => $subject, 'body' => implode("\n", $lines)];
}

/** Builds the Graph client from mail/mail-config.php (same credentials as meeting invites). */
function relationships_todo_cal_client(): object
{
    $configPath = __DIR__ . '/../../mail/mail-config.php';
    if (!is_file($configPath)) {
        throw new RelationshipsTodoCalendarError('Calendar is not configured on this server yet (mail/mail-config.php is missing).', 500);
    }
    $config = require $configPath;
    require_once __DIR__ . '/../../mail/graph-calendar.php';
    return new GraphCalendar(
        tenantId: (string) $config['tenant_id'],
        clientId: (string) $config['client_id'],
        clientSecret: (string) $config['client_secret'],
    );
}

/** Public shape of one calendar row. */
function relationships_todo_cal_out(array $r): array
{
    return [
        'source' => (string) $r['source'],
        'todo_id' => (int) $r['todo_id'],
        'start_local' => (string) $r['start_local'],
        'end_local' => (string) $r['end_local'],
    ];
}

/** Every to-do the signed-in rep has put on their calendar: [{source, todo_id, start_local, end_local}]. */
function relationships_todo_cal_status(PDO $pdo, string $userEmail): array
{
    $stmt = $pdo->prepare('SELECT source, todo_id, start_local, end_local FROM todo_calendar_events WHERE user_email = :e');
    $stmt->execute([':e' => strtolower($userEmail)]);
    return array_map('relationships_todo_cal_out', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Adds (or moves) the to-do's block on $userEmail's calendar. $calendar is a GraphCalendar or
 * anything with the same createEvent/updateEvent methods (tests). Returns relationships_todo_cal_out().
 * The caller has already checked the rep may see this to-do's customer.
 */
function relationships_todo_cal_add(PDO $pdo, string $userEmail, array $todo, string $source, string $date, string $start, int $minutes, ?object $calendar = null): array
{
    $userEmail = strtolower(trim($userEmail));
    if ($userEmail === '') {
        throw new RelationshipsTodoCalendarError('Your account has no email address, so there’s no calendar to add this to.');
    }
    if (!empty($todo['completed_at']) || !empty($todo['removed_at'])) {
        throw new RelationshipsTodoCalendarError('This to-do is already done.');
    }
    $t = relationships_todo_cal_times($date, $start, $minutes);
    $text = relationships_todo_cal_event_text($todo);

    require_once __DIR__ . '/../../mail/graph-calendar.php';
    $payload = GraphCalendar::buildEventPayload($text['subject'], $text['body'], $t['start_local'], $t['end_local'], []);
    $payload['isReminderOn'] = true;
    $payload['reminderMinutesBeforeStart'] = 15;
    $payload['showAs'] = 'busy';

    $existing = $pdo->prepare('SELECT event_id FROM todo_calendar_events WHERE source = :s AND todo_id = :id AND user_email = :e');
    $existing->execute([':s' => $source, ':id' => (int) $todo['id'], ':e' => $userEmail]);
    $eventId = $existing->fetchColumn() ?: null;

    $calendar ??= relationships_todo_cal_client();
    $moved = false;
    if ($eventId !== null) {
        try {
            $calendar->updateEvent($userEmail, (string) $eventId, $payload);
            $moved = true;
        } catch (Throwable $e) {
            // Most often the rep deleted it in Outlook -- fall through and make a new one.
            error_log('[todo-calendar] move failed, creating a new event: ' . $e->getMessage());
        }
    }
    if (!$moved) {
        // transactionId: a retried click for the same to-do, rep and time can't double-book.
        $txn = 'hub-todo-' . $source . '-' . (int) $todo['id'] . '-' . substr(sha1($userEmail . '|' . $t['start_local'] . '|' . $t['end_local']), 0, 12);
        $res = $calendar->createEvent($userEmail, $payload, $txn);
        $eventId = (string) $res['id'];
    }

    $pdo->prepare(
        'INSERT INTO todo_calendar_events (source, todo_id, user_email, event_id, start_local, end_local, updated_at)
         VALUES (:s, :id, :e, :ev, :st, :en, datetime(\'now\'))
         ON CONFLICT(source, todo_id, user_email) DO UPDATE SET
           event_id = excluded.event_id, start_local = excluded.start_local, end_local = excluded.end_local, updated_at = excluded.updated_at'
    )->execute([':s' => $source, ':id' => (int) $todo['id'], ':e' => $userEmail, ':ev' => $eventId, ':st' => $t['start_local'], ':en' => $t['end_local']]);

    return relationships_todo_cal_out(['source' => $source, 'todo_id' => (int) $todo['id'], 'start_local' => $t['start_local'], 'end_local' => $t['end_local']]);
}

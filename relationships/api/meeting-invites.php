<?php
declare(strict_types=1);

/**
 * relationships/api/meeting-invites.php
 *
 * Added 2026-11-30 -- Relationships meetings reimagined as real Outlook
 * appointments, per Michael: a meeting still has a subject and a body
 * (notes), but is now SCHEDULED (date + start/end time), can INVITE people
 * (CodeBlue staff and outside contacts alike, by email address), and the
 * signed-in rep is the ORGANIZER -- the invitation goes out as them and the
 * event lands on their own Outlook calendar. Edits and cancellations from
 * the Hub flow through to that same event (Exchange re-notifies attendees).
 *
 * FUNCTIONS ONLY, no top-level execution -- loaded via meetings-core.php
 * (which meetings.php and outlook-addin.php both require); the validators
 * below call relationships_respond() from _util.php, already loaded by then.
 *
 * Same standing posture as every other write in this integration: the
 * meeting is saved LOCALLY first, unconditionally; the Outlook call is then
 * attempted and its outcome recorded on the row (outlook_status =
 * 'pushed' | 'error' | 'skipped' | 'cancelled', outlook_error = message).
 * A Graph failure NEVER blocks or reverts the local save -- it surfaces as
 * a warning on the meeting, exactly like a ConnectWise failure does.
 *
 * One deliberate exception to "attempt it": a meeting whose start is
 * already in the PAST is logged only (outlook_status 'skipped'), never sent
 * to Outlook -- logging a meeting that already happened is the original
 * purpose of this box, and it must not email people a stale invitation.
 * Naming attendees on a past meeting is rejected outright (400) rather
 * than silently dropped.
 *
 * Needs the Calendars.ReadWrite APPLICATION permission on the mail app
 * registration -- see mail/graph-calendar.php's header.
 */

const RELATIONSHIPS_INTERNAL_EMAIL_DOMAIN = 'codebluetechnology.com';
const RELATIONSHIPS_MEETING_MAX_ATTENDEES = 50;

/**
 * Validates + normalizes the attendee list from a request body.
 *
 * Accepts either plain email strings or {email, name?} objects. Emails are
 * lower-cased, de-duplicated, and the organizer's own address is dropped
 * (the organizer is implicitly on the event -- listing them as an attendee
 * would just invite them to their own meeting). Responds 400 and exits on
 * a malformed address or too many attendees.
 *
 * @param mixed $raw
 * @return array<int,array{email:string,name:?string,internal:bool}>
 */
function relationships_meeting_invite_parse_attendees($raw, string $organizerEmail): array
{
    if ($raw === null || $raw === '' || $raw === []) {
        return [];
    }
    if (!is_array($raw)) {
        relationships_respond(400, ['ok' => false, 'error' => 'Attendees must be a list of email addresses.']);
    }
    $organizer = strtolower(trim($organizerEmail));
    $seen = [];
    $out = [];
    foreach ($raw as $item) {
        $email = is_array($item) ? (string) ($item['email'] ?? '') : (string) $item;
        $name = is_array($item) ? trim((string) ($item['name'] ?? '')) : '';
        $email = strtolower(trim($email));
        if ($email === '') {
            continue;
        }
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            relationships_respond(400, ['ok' => false, 'error' => 'Not a valid email address: ' . mb_substr($email, 0, 80)]);
        }
        if ($email === $organizer || isset($seen[$email])) {
            continue;
        }
        $seen[$email] = true;
        $domain = substr($email, (int) strrpos($email, '@') + 1);
        $out[] = [
            'email' => $email,
            'name' => $name !== '' ? mb_substr($name, 0, 120) : null,
            'internal' => $domain === RELATIONSHIPS_INTERNAL_EMAIL_DOMAIN,
        ];
    }
    if (count($out) > RELATIONSHIPS_MEETING_MAX_ATTENDEES) {
        relationships_respond(400, ['ok' => false, 'error' => 'Too many attendees (' . RELATIONSHIPS_MEETING_MAX_ATTENDEES . ' max).']);
    }
    return $out;
}

/**
 * Validates date + start + end for a scheduled meeting and returns the
 * Eastern wall-clock strings Graph wants, plus whether the start is already
 * past. Responds 400 and exits when end isn't after start (meetings don't
 * span midnight here -- one date, two clock times).
 *
 * @return array{start_local:string,end_local:string,is_past:bool}
 */
function relationships_meeting_invite_times(string $date, string $start, string $end): array
{
    $start = relationships_meetings_validate_time($start);
    $end = relationships_meetings_validate_time($end);
    if ($start === null || $end === null) {
        relationships_respond(400, ['ok' => false, 'error' => 'A scheduled meeting needs both a start time and an end time.']);
    }
    if ($end <= $start) { // zero-padded HH:MM compares correctly as a string
        relationships_respond(400, ['ok' => false, 'error' => 'The end time must be after the start time.']);
    }
    $tz = new DateTimeZone('America/New_York');
    $startLocal = $date . 'T' . $start . ':00';
    $startDt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $startLocal, $tz);
    if ($startDt === false || $startDt->format('Y-m-d\TH:i:s') !== $startLocal) {
        relationships_respond(400, ['ok' => false, 'error' => 'Invalid meeting date.']);
    }
    return [
        'start_local' => $startLocal,
        'end_local' => $date . 'T' . $end . ':00',
        'is_past' => $startDt < new DateTimeImmutable('now', $tz),
    ];
}

/** Builds the Graph client from mail/mail-config.php. Throws RuntimeException if mail isn't configured. */
function relationships_meeting_invite_calendar(): GraphCalendar
{
    $configPath = __DIR__ . '/../../mail/mail-config.php';
    if (!is_file($configPath)) {
        throw new RuntimeException('Calendar is not configured on this server yet (mail/mail-config.php is missing).');
    }
    /** @var array $config */
    $config = require $configPath;
    require_once __DIR__ . '/../../mail/graph-calendar.php';
    return new GraphCalendar(
        tenantId: (string) $config['tenant_id'],
        clientId: (string) $config['client_id'],
        clientSecret: (string) $config['client_secret'],
    );
}

/** Replaces a meeting's stored attendee rows with $attendees. */
function relationships_meeting_invite_save_attendees(PDO $pdo, int $meetingId, array $attendees): void
{
    $pdo->prepare('DELETE FROM meeting_attendees WHERE meeting_id = :id')->execute([':id' => $meetingId]);
    $ins = $pdo->prepare('INSERT INTO meeting_attendees (meeting_id, email, name, is_internal) VALUES (:mid, :email, :name, :int)');
    foreach ($attendees as $a) {
        $ins->execute([':mid' => $meetingId, ':email' => $a['email'], ':name' => $a['name'], ':int' => $a['internal'] ? 1 : 0]);
    }
}

/**
 * Attendees for a set of meeting ids, keyed by meeting id.
 *
 * @param int[] $meetingIds
 * @return array<int,array<int,array{email:string,name:?string,internal:bool}>>
 */
function relationships_meeting_invite_attendees_for(PDO $pdo, array $meetingIds): array
{
    if (!$meetingIds) {
        return [];
    }
    $in = implode(',', array_fill(0, count($meetingIds), '?'));
    $stmt = $pdo->prepare("SELECT meeting_id, email, name, is_internal FROM meeting_attendees WHERE meeting_id IN ($in) ORDER BY id ASC");
    $stmt->execute(array_values($meetingIds));
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int) $r['meeting_id']][] = [
            'email' => (string) $r['email'],
            'name' => $r['name'] !== null ? (string) $r['name'] : null,
            'internal' => (int) $r['is_internal'] === 1,
        ];
    }
    return $out;
}

/** Records the outcome of an Outlook attempt on the meeting row. */
function relationships_meeting_invite_record(PDO $pdo, int $meetingId, string $status, ?string $error, ?string $eventId = null, ?string $organizerEmail = null): void
{
    if ($eventId !== null) {
        // outlook_organizer_email: whose calendar the event lives on. Edits
        // and cancellations MUST go to THIS mailbox even when a different
        // rep (e.g. a coordinator covering the account) clicks Edit.
        $pdo->prepare('UPDATE customer_meetings SET outlook_status = :s, outlook_error = :e, outlook_event_id = :ev, outlook_organizer_email = :org WHERE id = :id')
            ->execute([':s' => $status, ':e' => $error !== null ? substr($error, 0, 4000) : null, ':ev' => $eventId, ':org' => $organizerEmail, ':id' => $meetingId]);
    } else {
        $pdo->prepare('UPDATE customer_meetings SET outlook_status = :s, outlook_error = :e WHERE id = :id')
            ->execute([':s' => $status, ':e' => $error !== null ? substr($error, 0, 4000) : null, ':id' => $meetingId]);
    }
}

/**
 * Creates the Outlook event for a meeting and records the outcome.
 * $t is relationships_meeting_invite_times()'s result.
 *
 * @param array<int,array{email:string,name:?string,internal:bool}> $attendees
 */
function relationships_meeting_invite_create_event(PDO $pdo, array $user, int $meetingId, string $subject, string $notes, array $t, array $attendees, ?GraphCalendar $calendar = null): void
{
    if ($t['is_past']) {
        relationships_meeting_invite_record($pdo, $meetingId, 'skipped', null);
        return;
    }
    $organizer = trim((string) ($user['email'] ?? ''));
    if ($organizer === '') {
        relationships_meeting_invite_record($pdo, $meetingId, 'error', 'Your account has no email address, so the invitation could not be sent as you.');
        return;
    }
    try {
        $calendar ??= relationships_meeting_invite_calendar();
        $payload = GraphCalendar::buildEventPayload($subject, $notes, $t['start_local'], $t['end_local'], $attendees);
        // transactionId = this meeting's row id: a retried create for the
        // same meeting can never double-book the rep's calendar.
        $res = $calendar->createEvent($organizer, $payload, 'hub-meeting-' . $meetingId);
        relationships_meeting_invite_record($pdo, $meetingId, 'pushed', null, $res['id'], $organizer);
    } catch (Throwable $e) {
        error_log('[meetings:outlook create] ' . $e->getMessage());
        relationships_meeting_invite_record($pdo, $meetingId, 'error', $e->getMessage());
    }
}

/**
 * Pushes an edited meeting to its existing Outlook event (Exchange notifies
 * attendees of the change itself). If there's no event yet -- an older
 * meeting, or a create that failed earlier -- creates one instead, so an
 * edit that adds a time/attendees to an old meeting still gets it onto the
 * calendar.
 *
 * @param array<int,array{email:string,name:?string,internal:bool}> $attendees
 */
function relationships_meeting_invite_update_event(PDO $pdo, array $user, int $meetingId, ?string $existingEventId, ?string $organizerEmail, string $subject, string $notes, array $t, array $attendees, ?GraphCalendar $calendar = null): void
{
    if ($existingEventId === null || $existingEventId === '' || $organizerEmail === null || $organizerEmail === '') {
        relationships_meeting_invite_create_event($pdo, $user, $meetingId, $subject, $notes, $t, $attendees, $calendar);
        return;
    }
    // An edit to a meeting whose start has already passed (typically fixing
    // the notes after it happened) stays local -- re-sending an update to
    // attendees about a meeting that's over would just be noise. The
    // existing event and its outlook_status are left exactly as they were.
    if ($t['is_past']) {
        return;
    }
    try {
        $calendar ??= relationships_meeting_invite_calendar();
        $payload = GraphCalendar::buildEventPayload($subject, $notes, $t['start_local'], $t['end_local'], $attendees);
        $calendar->updateEvent($organizerEmail, $existingEventId, $payload);
        relationships_meeting_invite_record($pdo, $meetingId, 'pushed', null);
    } catch (Throwable $e) {
        error_log('[meetings:outlook update] ' . $e->getMessage());
        relationships_meeting_invite_record($pdo, $meetingId, 'error', $e->getMessage());
    }
}

/**
 * Cancels a meeting's Outlook event (attendees get a cancellation; with no
 * attendees the event is simply deleted -- see GraphCalendar::cancelEvent()).
 * Returns ['status' => 'cancelled'|'error'|'skipped', 'error' => ?string]
 * and records it on the row. 'skipped' = there was no event to cancel.
 *
 * @return array{status:string,error:?string}
 */
function relationships_meeting_invite_cancel_event(PDO $pdo, int $meetingId, ?string $eventId, ?string $organizerEmail, bool $hasAttendees, string $cancelledByName, ?GraphCalendar $calendar = null): array
{
    if ($eventId === null || $eventId === '' || $organizerEmail === null || $organizerEmail === '') {
        relationships_meeting_invite_record($pdo, $meetingId, 'skipped', null);
        return ['status' => 'skipped', 'error' => null];
    }
    try {
        $calendar ??= relationships_meeting_invite_calendar();
        $calendar->cancelEvent($organizerEmail, $eventId, 'Cancelled by ' . $cancelledByName . ' from CodeBlue Relationships.', $hasAttendees);
        relationships_meeting_invite_record($pdo, $meetingId, 'cancelled', null);
        return ['status' => 'cancelled', 'error' => null];
    } catch (Throwable $e) {
        error_log('[meetings:outlook cancel] ' . $e->getMessage());
        relationships_meeting_invite_record($pdo, $meetingId, 'error', $e->getMessage());
        return ['status' => 'error', 'error' => $e->getMessage()];
    }
}

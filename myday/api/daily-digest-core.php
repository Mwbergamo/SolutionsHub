<?php
/**
 * myday/api/daily-digest-core.php
 *
 * The Daily Digest email -- added 2026-12-17 per Michael: "a daily digest
 * email that is sent out to each rep with key data points on it ...
 * personalized to the rep, Michael's should include all reps data points
 * for oversight." Layout is "Option B: Priority stack" from the design
 * canvas Michael picked the same day:
 *
 *   DO TODAY      past-due to-dos (general + meeting to-dos assigned to the
 *                 rep) and PeopleFirst customers with no check-in in 90+ days
 *   PROFITABILITY accounts whose agreement is losing money this year, or whose
 *                 Non-Billed Agreement Hours jumped last month. Added 2026-12-28
 *                 per Michael; rules in finance_recap_alerts()
 *                 (relationships/api/finance-recap-core.php). Goes to the
 *                 account's Client Coordinator and territory manager, who can
 *                 all open the Billing Recap card. Left out when there are none.
 *   PREP FOR      the rep's meetings in the next 7 days that have open to-dos
 *   OPEN TO-DOS   every other open to-do (general + meeting, dated or not) on
 *                 the accounts the person is Client Coordinator or territory
 *                 manager for, whoever it's assigned to, plus their own open
 *                 to-dos on any account; grouped by account. Added 2026-12-28
 *                 per Michael. Anything already listed above isn't repeated.
 *   NEXT 30 DAYS  PeopleFirst check-ins coming due (hitting 90 days within 30
 *                 days) and Microsoft 365 renewals, merged, soonest first
 *
 * Decisions (Michael, 2026-12-17):
 *   - "Coming due in the next 30 days" = PeopleFirst customers whose 90-day
 *     check-in falls due within the next 30 days (last check-in 60-89 days ago).
 *   - Sent every weekday, always -- even a rep with nothing in it gets one.
 *   - Each to-do in a rep's own sections has an "Add to Outlook" link
 *     (added later the same day). It opens Relationships with the Add to
 *     Outlook picker for that to-do (relationships/api/todo-calendar.php);
 *     the rep confirms the time there. Deliberately not a one-click link
 *     that creates the event: mail scanners open links in emails, and that
 *     would put blocks on calendars nobody asked for.
 *
 * Who owns what
 *   - Recipients are the fixed to-do roster (relationships_todo_roster() in
 *     catalog.php) at their ConnectWise office email
 *     (relationships_todo_roster_cw_email()) -- the same people and addresses
 *     the "We have a next step!" to-do email already goes to.
 *   - To-dos: assigned_to_name, same as My Day's Today's Must-Dos (digest.php).
 *   - Territory manager: whoever Territory Admin assigns the account's
 *     territory to (crc_territory_reps, by email). An account whose territory
 *     has nobody assigned only reaches its coordinator and the team version.
 *   - Meetings: the rep logged it, a to-do on it is assigned to them, or they
 *     are an internal invitee (meeting_attendees). Cancelled meetings and the
 *     hidden "Email To-Dos" placeholder meetings are skipped.
 *   - PeopleFirst check-ins and M365 renewals: the customer's Client
 *     Coordinator (customers.coordinator_name from the ConnectWise Team tab),
 *     matched to a roster name by full name or by ConnectWise identifier =
 *     email local part -- the same match relationships_coordinator_context()
 *     uses for the coordinator filter. A client with no coordinator, or one
 *     whose coordinator isn't on the roster, still shows in the oversight
 *     email so nothing falls through.
 *   - Oversight: every address in RELATIONSHIPS_TERRITORY_ADMIN_EMAILS
 *     (territory-access.php, today just Michael) gets the team version
 *     instead of the plain rep email -- team scoreboard, team-wide lists,
 *     then their own items.
 *
 * The 90-day check-in rule here is the digest's own; the PeopleFirst queue in
 * Relationships (peoplefirst.php) still uses its calendar-month rule.
 *
 * Reads only. Sending + the once-a-day log live in daily-digest-cron.php;
 * an admin preview lives in daily-digest.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../relationships/api/_util.php';
require_once __DIR__ . '/../../relationships/api/catalog.php';
require_once __DIR__ . '/../../relationships/api/territory-access.php';
require_once __DIR__ . '/../../relationships/api/sherweb-core.php';
require_once __DIR__ . '/../../relationships/api/finance-recap-core.php';

const DAILY_DIGEST_PORTAL_URL = 'https://portal.codebluetechnology.com';
const DAILY_DIGEST_LOGO_URL = 'https://portal.codebluetechnology.com/assets/email/codeblue-logo.png';
const DAILY_DIGEST_CHECKIN_DAYS = 90;   // a PeopleFirst client needs a check-in at least this often
const DAILY_DIGEST_LOOKAHEAD_DAYS = 30; // "coming due" window for check-ins (M365 uses Sherweb's warning_days)
const DAILY_DIGEST_MEETING_DAYS = 7;    // meetings this far ahead show under Prep For
const DAILY_DIGEST_NO_COORDINATOR = 'No coordinator';
const DAILY_DIGEST_PROFIT_LIMIT = 10; // accounts listed under Profitability per email
const DAILY_DIGEST_OPEN_TODO_LIMIT = 40; // open to-dos listed per email before "See all"

/* ------------------------------------------------------------------ dates */

function daily_digest_today(): string
{
    return $GLOBALS['daily_digest_today'] ?? (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->format('Y-m-d');
}

function daily_digest_days_between(string $fromYmd, string $toYmd): int
{
    $a = new DateTimeImmutable(substr($fromYmd, 0, 10) . ' 00:00:00', new DateTimeZone('UTC'));
    $b = new DateTimeImmutable(substr($toYmd, 0, 10) . ' 00:00:00', new DateTimeZone('UTC'));
    return (int) round(($b->getTimestamp() - $a->getTimestamp()) / 86400);
}

function daily_digest_add_days(string $ymd, int $days): string
{
    return (new DateTimeImmutable(substr($ymd, 0, 10)))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

/** "Dec 17" */
function daily_digest_short_date(string $ymd): string
{
    $d = date_create(substr($ymd, 0, 10));
    return $d ? $d->format('M j') : $ymd;
}

/** "Thu, Dec 17" */
function daily_digest_day_date(string $ymd): string
{
    $d = date_create(substr($ymd, 0, 10));
    return $d ? $d->format('D, M j') : $ymd;
}

/** "14:30" -> "2:30 PM"; '' when not a clock time. */
function daily_digest_clock(?string $hhmm): string
{
    if ($hhmm === null || !preg_match('/^(\d{1,2}):(\d{2})/', $hhmm, $m)) {
        return '';
    }
    $h = (int) $m[1];
    return (($h % 12) ?: 12) . ':' . $m[2] . ' ' . ($h < 12 ? 'AM' : 'PM');
}

function daily_digest_plural(int $n, string $one, ?string $many = null): string
{
    return $n . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
}

/* ------------------------------------------------------------------ people */

/**
 * The reps who get an email: [name => ['name', 'email', 'first_name', 'oversight']].
 * Roster order is kept (it's how Michael lists his team everywhere else).
 */
function daily_digest_recipients(): array
{
    $out = [];
    foreach (relationships_todo_roster() as $name) {
        $email = relationships_todo_roster_cw_email($name);
        if ($email === null || $email === '') {
            continue;
        }
        $out[$name] = [
            'name' => $name,
            'email' => $email,
            'first_name' => strtok($name, ' ') ?: $name,
            'oversight' => relationships_is_territory_admin_email($email),
        ];
    }
    return $out;
}

/**
 * Maps a customers.coordinator_name/_identifier pair to the people it names: roster names where they
 * match (by full name, or ConnectWise identifier = the roster email's local part), the coordinator's own
 * ConnectWise name otherwise, or [DAILY_DIGEST_NO_COORDINATOR] when the Team tab has nobody.
 */
function daily_digest_owners(?string $coordinatorNames, ?string $coordinatorIdentifiers, array $recipients): array
{
    $names = array_values(array_filter(array_map('trim', explode(',', (string) $coordinatorNames)), 'strlen'));
    if ($names === []) {
        return [DAILY_DIGEST_NO_COORDINATOR];
    }
    $idents = array_map('trim', explode(',', (string) $coordinatorIdentifiers));
    $owners = [];
    foreach ($names as $i => $n) {
        $ident = strtolower($idents[$i] ?? '');
        $match = null;
        foreach ($recipients as $r) {
            $local = strtolower((string) strstr($r['email'], '@', true));
            if (strcasecmp($r['name'], $n) === 0 || ($ident !== '' && $ident === $local)) {
                $match = $r['name'];
                break;
            }
        }
        $owners[] = $match ?? $n;
    }
    return array_values(array_unique($owners));
}

/**
 * territory_name => [person, ...] from Territory Admin's assignments: the roster name where the email
 * matches, otherwise their ConnectWise name, otherwise the email itself.
 */
function daily_digest_territory_managers(PDO $pdo, array $recipients): array
{
    $byEmail = [];
    foreach ($pdo->query('SELECT lower(email) AS email, name FROM cw_members ORDER BY cw_member_id DESC')->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $byEmail[(string) $m['email']] = (string) $m['name'];
    }
    foreach ($recipients as $name => $r) {
        $byEmail[strtolower($r['email'])] = $name;
    }
    $out = [];
    foreach ($pdo->query('SELECT lower(email) AS email, territory_name FROM crc_territory_reps ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $out[(string) $t['territory_name']][] = $byEmail[(string) $t['email']] ?? (string) $t['email'];
    }
    return array_map(static fn (array $n): array => array_values(array_unique($n)), $out);
}

/* ------------------------------------------------------------------ data */

/** Opens Relationships with the Add to Outlook picker for one to-do ('general' | 'meeting'). */
function daily_digest_calendar_url(string $source, int $id): string
{
    return DAILY_DIGEST_PORTAL_URL . '/relationships/index.html?view=rep-todos&add_to_outlook=' . rawurlencode(($source === 'general' ? 'general' : 'meeting') . ':' . $id);
}

/** The small "Add to Outlook" link shown next to a to-do. */
function daily_digest_calendar_link(string $source, int $id): string
{
    return '<a href="' . htmlspecialchars(daily_digest_calendar_url($source, $id), ENT_QUOTES, 'UTF-8') . '" style="color:#2F5FBF;font-weight:700;text-decoration:none;white-space:nowrap;">+ Add to Outlook</a>';
}

function daily_digest_customer_url(?string $connectwiseId): string
{
    $cw = trim((string) $connectwiseId);
    return DAILY_DIGEST_PORTAL_URL . '/relationships/' . ($cw !== '' && ctype_digit($cw) ? '?cw_company=' . rawurlencode($cw) : '');
}

/** One person's empty sections. */
function daily_digest_blank_person(string $name, ?array $recipient): array
{
    return [
        'name' => $name,
        'email' => $recipient['email'] ?? null,
        'first_name' => $recipient['first_name'] ?? $name,
        'oversight' => (bool) ($recipient['oversight'] ?? false),
        'is_recipient' => $recipient !== null,
        'past_due' => [],
        'pf_overdue' => [],
        'profit' => [],
        'meetings' => [],
        'account_todos' => [],
        'upcoming' => [],
    ];
}

/**
 * Everything every email needs, gathered in one pass:
 *   ['today' => 'YYYY-MM-DD', 'people' => [name => person], 'recipients' => [...], 'm365_window' => int]
 * people holds every roster rep plus any non-roster coordinator / "No coordinator" bucket that owns
 * something (those only appear in the oversight email).
 */
function daily_digest_build(PDO $pdo, ?string $today = null): array
{
    $today = $today ?? daily_digest_today();
    $recipients = daily_digest_recipients();
    $people = [];
    foreach ($recipients as $name => $r) {
        $people[$name] = daily_digest_blank_person($name, $r);
    }
    $person = static function (string $name) use (&$people, $recipients): string {
        if (!isset($people[$name])) {
            $people[$name] = daily_digest_blank_person($name, $recipients[$name] ?? null);
        }
        return $name;
    };
    $rosterByLower = [];
    foreach ($recipients as $name => $r) {
        $rosterByLower[strtolower($name)] = $name;
    }
    $rosterName = static fn (string $n): ?string => $rosterByLower[strtolower(trim($n))] ?? null;

    $activeCustomer = "COALESCE(c.cw_bucket, '') != 'excluded' AND COALESCE(c.is_duplicate_hidden, 0) = 0";

    // ---- Past-due to-dos (general + meeting), assigned to a roster rep -------------------------
    $todoRows = $pdo->prepare(
        "SELECT 'general' AS source, t.id, t.description, t.assigned_to_name, t.due_date, c.name AS customer_name, c.connectwise_id
           FROM general_todos t JOIN customers c ON c.id = t.customer_id
          WHERE t.completed_at IS NULL AND t.removed_at IS NULL AND t.due_date IS NOT NULL AND t.due_date != '' AND t.due_date < :today
         UNION ALL
         SELECT 'meeting' AS source, t.id, t.description, t.assigned_to_name, t.due_date, c.name AS customer_name, c.connectwise_id
           FROM meeting_tasks t JOIN customers c ON c.id = t.customer_id JOIN customer_meetings m ON m.id = t.meeting_id
          WHERE t.completed_at IS NULL AND m.cancelled_at IS NULL AND t.due_date IS NOT NULL AND t.due_date != '' AND t.due_date < :today"
    );
    $todoRows->execute([':today' => $today]);
    foreach ($todoRows->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $owner = $rosterName((string) $t['assigned_to_name']) ?? trim((string) $t['assigned_to_name']);
        if ($owner === '') {
            continue;
        }
        $people[$person($owner)]['past_due'][] = [
            'source' => (string) $t['source'],
            'id' => (int) $t['id'],
            'description' => (string) $t['description'],
            'customer_name' => (string) $t['customer_name'],
            'customer_url' => daily_digest_customer_url($t['connectwise_id']),
            'due_date' => substr((string) $t['due_date'], 0, 10),
            'days_late' => daily_digest_days_between((string) $t['due_date'], $today),
        ];
    }

    // ---- Meetings in the next 7 days with open to-dos -----------------------------------------
    $until = daily_digest_add_days($today, DAILY_DIGEST_MEETING_DAYS);
    $meetStmt = $pdo->prepare(
        "SELECT m.id, m.subject, m.meeting_date, m.meeting_time, m.logged_by_name, c.name AS customer_name, c.connectwise_id
           FROM customer_meetings m JOIN customers c ON c.id = m.customer_id
          WHERE m.cancelled_at IS NULL AND m.meeting_date >= :today AND m.meeting_date <= :until
            AND m.id NOT IN (SELECT email_todos_meeting_id FROM customers WHERE email_todos_meeting_id IS NOT NULL)
            AND EXISTS (SELECT 1 FROM meeting_tasks t WHERE t.meeting_id = m.id AND t.completed_at IS NULL)
          ORDER BY m.meeting_date ASC, COALESCE(m.meeting_time, '') ASC, m.id ASC"
    );
    $meetStmt->execute([':today' => $today, ':until' => $until]);
    $taskStmt = $pdo->prepare('SELECT id, description, assigned_to_name, due_date FROM meeting_tasks WHERE meeting_id = :id AND completed_at IS NULL ORDER BY id ASC');
    $attStmt = $pdo->prepare('SELECT lower(email) FROM meeting_attendees WHERE meeting_id = :id AND is_internal = 1');
    foreach ($meetStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $taskStmt->execute([':id' => $m['id']]);
        $tasks = [];
        $owners = [];
        if (($n = $rosterName((string) $m['logged_by_name'])) !== null) {
            $owners[$n] = true;
        }
        foreach ($taskStmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $assignee = $rosterName((string) $t['assigned_to_name']) ?? trim((string) $t['assigned_to_name']);
            if (isset($recipients[$assignee])) {
                $owners[$assignee] = true;
            }
            $due = $t['due_date'] ? substr((string) $t['due_date'], 0, 10) : null;
            $tasks[] = ['id' => (int) $t['id'], 'description' => (string) $t['description'], 'assigned_to' => $assignee, 'past_due' => $due !== null && $due < $today];
        }
        $attStmt->execute([':id' => $m['id']]);
        $attendeeEmails = $attStmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($recipients as $name => $r) {
            if (in_array(strtolower($r['email']), $attendeeEmails, true)) {
                $owners[$name] = true;
            }
        }
        $item = [
            'meeting_date' => substr((string) $m['meeting_date'], 0, 10),
            'meeting_time' => daily_digest_clock($m['meeting_time']),
            'subject' => (string) $m['subject'],
            'customer_name' => (string) $m['customer_name'],
            'customer_url' => daily_digest_customer_url($m['connectwise_id']),
            'logged_by' => (string) $m['logged_by_name'],
            'tasks' => $tasks,
        ];
        foreach (array_keys($owners) as $o) {
            $people[$person($o)]['meetings'][] = $item;
        }
    }

    // ---- Every other open to-do, by account: coordinator + territory manager + assignee --------
    $managers = daily_digest_territory_managers($pdo, $recipients);
    $listed = []; // person => ["source:id" => true] already shown to them above
    foreach ($people as $name => $p) {
        foreach ($p['past_due'] as $t) {
            $listed[$name][$t['source'] . ':' . $t['id']] = true;
        }
        foreach ($p['meetings'] as $m) {
            foreach ($m['tasks'] as $t) {
                $listed[$name]['meeting:' . $t['id']] = true;
            }
        }
    }
    $openTodos = []; // all of them once, for the team version (past-due ones have their own list there)
    $openRows = $pdo->query(
        "SELECT 'general' AS source, t.id, t.description, t.assigned_to_name, t.due_date, NULL AS meeting_subject,
                c.id AS customer_id, c.name AS customer_name, c.connectwise_id, c.territory_name, c.coordinator_name, c.coordinator_identifier
           FROM general_todos t JOIN customers c ON c.id = t.customer_id
          WHERE t.completed_at IS NULL AND t.removed_at IS NULL
         UNION ALL
         SELECT 'meeting' AS source, t.id, t.description, t.assigned_to_name, t.due_date, m.subject AS meeting_subject,
                c.id AS customer_id, c.name AS customer_name, c.connectwise_id, c.territory_name, c.coordinator_name, c.coordinator_identifier
           FROM meeting_tasks t JOIN customers c ON c.id = t.customer_id JOIN customer_meetings m ON m.id = t.meeting_id
          WHERE t.completed_at IS NULL AND m.cancelled_at IS NULL"
    );
    foreach ($openRows->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $due = $t['due_date'] ? substr((string) $t['due_date'], 0, 10) : null;
        $assignee = $rosterName((string) $t['assigned_to_name']) ?? trim((string) $t['assigned_to_name']);
        $item = [
            'source' => (string) $t['source'],
            'id' => (int) $t['id'],
            'description' => (string) $t['description'],
            'assigned_to' => $assignee,
            'meeting_subject' => $t['meeting_subject'] !== null ? (string) $t['meeting_subject'] : null,
            'due_date' => $due,
            'days_late' => $due !== null && $due < $today ? daily_digest_days_between($due, $today) : 0,
            'customer_id' => (int) $t['customer_id'],
            'customer_name' => (string) $t['customer_name'],
            'customer_url' => daily_digest_customer_url($t['connectwise_id']),
        ];
        if ($item['days_late'] === 0) {
            $openTodos[] = $item;
        }
        $roles = [];
        foreach (daily_digest_owners($t['coordinator_name'], $t['coordinator_identifier'], $recipients) as $o) {
            if ($o !== DAILY_DIGEST_NO_COORDINATOR) {
                $roles[$o][] = 'CRC';
            }
        }
        foreach ($managers[(string) $t['territory_name']] ?? [] as $o) {
            $roles[$o][] = 'territory manager';
        }
        if ($assignee !== '' && !isset($roles[$assignee])) {
            $roles[$assignee] = [];
        }
        foreach ($roles as $o => $r) {
            $o = (string) $o;
            if (!isset($listed[$o][$item['source'] . ':' . $item['id']])) {
                $people[$person($o)]['account_todos'][] = $item + ['roles' => $r];
            }
        }
    }

    // ---- Profitability alerts: coordinator + territory manager --------------------------------
    // Never lets a Billing Recap problem stop the email: the team version says the alerts are paused.
    $profit = [];
    $profitNote = null;
    try {
        $recap = $GLOBALS['daily_digest_recap_pdo'] ?? finance_recap_db();
        $profitNote = finance_recap_alerts_blocked($recap);
        $rows = $profitNote !== null ? [] : $pdo->query(
            "SELECT c.name, c.connectwise_id, c.billing_cadence, c.territory_name, c.coordinator_name, c.coordinator_identifier FROM customers c
              WHERE {$activeCustomer} AND COALESCE(c.is_prospect_only, 0) = 0 AND c.connectwise_id GLOB '[0-9]*'
                AND c.name NOT LIKE 'CodeBlue Technology%'" // our own company: internal time, never a loss
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $c) {
            $alerts = finance_recap_alerts($recap, (int) $c['connectwise_id'], $c['billing_cadence'] === 'annual', $today);
            if ($alerts === null) {
                continue;
            }
            $item = ['customer_name' => (string) $c['name'], 'customer_url' => daily_digest_customer_url($c['connectwise_id'])] + $alerts;
            $owners = array_values(array_unique(array_merge(
                array_diff(daily_digest_owners($c['coordinator_name'], $c['coordinator_identifier'], $recipients), [DAILY_DIGEST_NO_COORDINATOR]),
                $managers[(string) $c['territory_name']] ?? []
            )));
            $profit[] = $item + ['owners' => $owners];
            foreach ($owners as $o) {
                $people[$person((string) $o)]['profit'][] = $item;
            }
        }
    } catch (Throwable $e) {
        error_log('[daily-digest] profitability alerts failed: ' . $e->getMessage());
        $profitNote = 'the Billing Recap could not be read';
        $profit = [];
        foreach (array_keys($people) as $n) {
            $people[$n]['profit'] = [];
        }
    }
    // Biggest loss first, then the biggest jump in hours.
    $byLoss = static fn (array $a, array $b): int => [$b['loss']['amount'] ?? 0, $b['hours']['percent'] ?? 0, $a['customer_name']] <=> [$a['loss']['amount'] ?? 0, $a['hours']['percent'] ?? 0, $b['customer_name']];
    usort($profit, $byLoss);

    // ---- PeopleFirst check-ins (90-day rule), by Client Coordinator ---------------------------
    $pf = $pdo->query(
        "SELECT c.name, c.connectwise_id, c.last_client_checkin_at, c.coordinator_name, c.coordinator_identifier
           FROM customers c WHERE c.is_peoplefirst = 1 AND {$activeCustomer} ORDER BY c.name ASC"
    );
    foreach ($pf->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $last = $c['last_client_checkin_at'] ? substr((string) $c['last_client_checkin_at'], 0, 10) : null;
        $daysSince = $last !== null ? daily_digest_days_between($last, $today) : null;
        $owners = daily_digest_owners($c['coordinator_name'], $c['coordinator_identifier'], $recipients);
        $base = ['customer_name' => (string) $c['name'], 'customer_url' => daily_digest_customer_url($c['connectwise_id']), 'last_checkin' => $last];
        if ($daysSince === null || $daysSince >= DAILY_DIGEST_CHECKIN_DAYS) {
            foreach ($owners as $o) {
                $people[$person($o)]['pf_overdue'][] = $base + ['days_since' => $daysSince];
            }
        } elseif ($daysSince >= DAILY_DIGEST_CHECKIN_DAYS - DAILY_DIGEST_LOOKAHEAD_DAYS) {
            $due = daily_digest_add_days($last, DAILY_DIGEST_CHECKIN_DAYS);
            foreach ($owners as $o) {
                $people[$person($o)]['upcoming'][] = $base + ['type' => 'checkin', 'date' => $due, 'days_left' => daily_digest_days_between($today, $due)];
            }
        }
    }

    // ---- Microsoft 365 renewals (Sherweb), by Client Coordinator ------------------------------
    $renewals = relationships_sherweb_renewals($pdo, null, false, $today);
    if ($renewals['cards'] !== []) {
        $ids = array_column($renewals['cards'], 'customer_id');
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $coordStmt = $pdo->prepare("SELECT id, connectwise_id, coordinator_name, coordinator_identifier FROM customers WHERE id IN ($ph)");
        $coordStmt->execute($ids);
        $coord = [];
        foreach ($coordStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $coord[(int) $r['id']] = $r;
        }
        foreach ($renewals['cards'] as $card) {
            $cr = $coord[(int) $card['customer_id']] ?? ['connectwise_id' => null, 'coordinator_name' => null, 'coordinator_identifier' => null];
            $subs = $card['subscriptions'];
            $product = (string) ($subs[0]['product_name'] ?? 'Microsoft 365');
            if (count($subs) > 1) {
                $product .= ' + ' . (count($subs) - 1) . ' more';
            }
            $item = [
                'type' => 'm365',
                'date' => (string) $card['next_term_end_date'],
                'days_left' => (int) $card['days_left'],
                'customer_name' => (string) $card['customer_name'],
                'customer_url' => daily_digest_customer_url($cr['connectwise_id']),
                'product' => $product,
                'seats' => (int) $card['license_count'],
                'cancelling' => (int) $card['cancelling_count'] > 0,
                'needs_meeting' => $card['status'] === 'needs_meeting',
            ];
            foreach (daily_digest_owners($cr['coordinator_name'], $cr['coordinator_identifier'], $recipients) as $o) {
                $people[$person($o)]['upcoming'][] = $item;
            }
        }
    }

    // ---- Sort every list: most urgent first ----------------------------------------------------
    $byDue = static fn (array $a, array $b): int => [$a['due_date'] ?? '9999-99-99', $a['customer_name'], $a['id']] <=> [$b['due_date'] ?? '9999-99-99', $b['customer_name'], $b['id']];
    usort($openTodos, $byDue);
    foreach ($people as &$p) {
        usort($p['past_due'], static fn (array $a, array $b): int => [$b['days_late'], $a['customer_name']] <=> [$a['days_late'], $b['customer_name']]);
        usort($p['profit'], $byLoss);
        usort($p['account_todos'], $byDue); // soonest (or most overdue) first, undated last
        // Never-logged first, then longest since.
        usort($p['pf_overdue'], static fn (array $a, array $b): int => [$b['days_since'] ?? PHP_INT_MAX, $a['customer_name']] <=> [$a['days_since'] ?? PHP_INT_MAX, $b['customer_name']]);
        usort($p['upcoming'], static fn (array $a, array $b): int => [$a['date'], $a['type'], $a['customer_name']] <=> [$b['date'], $b['type'], $b['customer_name']]);
    }
    unset($p);

    return [
        'today' => $today,
        'people' => $people,
        'recipients' => $recipients,
        'open_todos' => $openTodos,
        'profit' => $profit,
        'profit_note' => $profitNote,
        'm365_window' => (int) $renewals['warning_days'],
    ];
}

/** Today's and coming-up counts for one person (drive the headline and the scoreboard). */
function daily_digest_counts(array $p): array
{
    return [
        'past_due' => count($p['past_due']),
        'pf_overdue' => count($p['pf_overdue']),
        'meetings' => count($p['meetings']),
        'account_todos' => count($p['account_todos']),
        'checkins_due' => count(array_filter($p['upcoming'], static fn (array $u): bool => $u['type'] === 'checkin')),
        'm365' => count(array_filter($p['upcoming'], static fn (array $u): bool => $u['type'] === 'm365')),
        'today' => count($p['past_due']) + count($p['pf_overdue']),
        'coming' => count($p['meetings']) + count($p['upcoming']),
    ];
}

/* ------------------------------------------------------------------ HTML */
// Email-client safe: tables + inline styles + Arial only (Outlook desktop ignores flexbox, web fonts and
// most of CSS). Colors are CodeBlue's brand blue/green with darker text shades that pass contrast on white.

function daily_digest_e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

const DAILY_DIGEST_FONT = 'font-family:Arial,Helvetica,sans-serif;';

function daily_digest_pill(string $label, string $bg): string
{
    return '<span style="display:inline-block;background:' . $bg . ';color:#FFFFFF;' . DAILY_DIGEST_FONT . 'font-size:11px;font-weight:700;letter-spacing:.06em;padding:4px 10px;border-radius:999px;">' . daily_digest_e($label) . '</span>';
}

function daily_digest_tag(string $label, string $fg, string $bg): string
{
    return '<span style="display:inline-block;background:' . $bg . ';color:' . $fg . ';' . DAILY_DIGEST_FONT . 'font-size:10.5px;font-weight:700;padding:2px 7px;border-radius:4px;">' . daily_digest_e($label) . '</span>';
}

/** A tier heading: pill + caption. */
function daily_digest_tier(string $label, string $bg, string $caption): string
{
    return '<tr><td style="padding:28px 32px 10px 32px;">' . daily_digest_pill($label, $bg) .
        '<span style="' . DAILY_DIGEST_FONT . 'font-size:13px;color:#5B6478;padding-left:10px;">' . daily_digest_e($caption) . '</span></td></tr>';
}

function daily_digest_subhead(string $text): string
{
    return '<div style="' . DAILY_DIGEST_FONT . 'font-size:11.5px;font-weight:700;color:#5B6478;text-transform:uppercase;letter-spacing:.04em;margin:6px 0 6px 0;">' . daily_digest_e($text) . '</div>';
}

/** A bordered list of rows: each [title, subtitle-html, right-text, right-color]. */
function daily_digest_list(array $rows, string $border, string $divider, ?string $moreHtml = null): string
{
    if ($rows === []) {
        return '';
    }
    $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid ' . $border . ';border-radius:8px;border-collapse:separate;">';
    $last = count($rows) - 1;
    foreach ($rows as $i => [$title, $sub, $right, $rightColor]) {
        $line = ($i < $last || $moreHtml !== null) ? 'border-bottom:1px solid ' . $divider . ';' : '';
        $html .= '<tr><td style="padding:11px 14px;' . $line . '">' .
            '<div style="' . DAILY_DIGEST_FONT . 'font-size:14px;font-weight:700;color:#1A2233;">' . $title . '</div>' .
            '<div style="' . DAILY_DIGEST_FONT . 'font-size:12px;color:#5B6478;margin-top:2px;">' . $sub . '</div></td>' .
            '<td align="right" valign="top" style="padding:11px 14px;white-space:nowrap;' . $line . DAILY_DIGEST_FONT . 'font-size:13px;font-weight:700;color:' . $rightColor . ';">' . daily_digest_e($right) . '</td></tr>';
    }
    if ($moreHtml !== null) {
        $html .= '<tr><td colspan="2" style="padding:10px 14px;background:#FDF3F4;' . DAILY_DIGEST_FONT . 'font-size:13px;font-weight:700;">' . $moreHtml . '</td></tr>';
    }
    return $html . '</table>';
}

function daily_digest_empty(string $text): string
{
    return '<div style="' . DAILY_DIGEST_FONT . 'font-size:13px;color:#5B6478;padding:10px 14px;border:1px dashed #CFD5E1;border-radius:8px;">' . daily_digest_e($text) . '</div>';
}

function daily_digest_link(string $url, string $text, string $color = '#1A2233'): string
{
    return '<a href="' . daily_digest_e($url) . '" style="color:' . $color . ';text-decoration:none;">' . daily_digest_e($text) . '</a>';
}

function daily_digest_more(int $total, int $shown, string $what): ?string
{
    if ($total <= $shown) {
        return null;
    }
    return daily_digest_link(DAILY_DIGEST_PORTAL_URL . '/relationships/', 'See all ' . $total . ' ' . $what . ' in Relationships →', '#2F5FBF');
}

/** "Rep name" suffix used in the team lists. */
function daily_digest_owner_suffix(?string $owner): string
{
    return $owner === null ? '' : ' · <b style="color:#3A4357;">' . daily_digest_e($owner) . '</b>';
}

/** DO TODAY: past-due to-dos + PeopleFirst 90+ days. $items are [item, owner|null]. */
function daily_digest_section_do_today(array $pastDue, array $pfOverdue, bool $team, ?int $limit = null): string
{
    $html = daily_digest_tier('DO TODAY', '#B23A45', 'Past due or out of compliance' . ($team ? ', oldest first' : ''));
    $html .= '<tr><td style="padding:0 32px;">';

    $html .= daily_digest_subhead('Past-due to-dos' . ($team ? ' · ' . count($pastDue) : ''));
    if ($pastDue === []) {
        $html .= daily_digest_empty('Nothing past due.');
    } else {
        $rows = [];
        foreach (array_slice($pastDue, 0, $limit ?? count($pastDue)) as [$t, $owner]) {
            $rows[] = [
                daily_digest_e($t['description']),
                daily_digest_link($t['customer_url'], $t['customer_name'], '#5B6478') . ' · due ' . daily_digest_e(daily_digest_short_date($t['due_date'])) . daily_digest_owner_suffix($owner)
                    . ($team ? '' : ' · ' . daily_digest_calendar_link($t['source'], $t['id'])),
                daily_digest_plural($t['days_late'], 'day') . ' late',
                '#B23A45',
            ];
        }
        $html .= daily_digest_list($rows, '#F1C9CD', '#F6DFE2', $limit !== null ? daily_digest_more(count($pastDue), $limit, 'past-due to-dos') : null);
    }

    $html .= '<div style="height:16px;line-height:16px;">&nbsp;</div>';
    $html .= daily_digest_subhead('PeopleFirst customers with no check-in in ' . DAILY_DIGEST_CHECKIN_DAYS . '+ days' . ($team ? ' · ' . count($pfOverdue) : ''));
    if ($pfOverdue === []) {
        $html .= daily_digest_empty('Every PeopleFirst customer has had a check-in in the last ' . DAILY_DIGEST_CHECKIN_DAYS . ' days.');
    } else {
        $rows = [];
        foreach (array_slice($pfOverdue, 0, $limit ?? count($pfOverdue)) as [$c, $owner]) {
            $rows[] = [
                daily_digest_link($c['customer_url'], $c['customer_name']),
                ($c['last_checkin'] ? 'Last check-in ' . daily_digest_e(daily_digest_short_date($c['last_checkin'])) : 'No check-in logged') . daily_digest_owner_suffix($owner),
                $c['days_since'] === null ? 'Never' : daily_digest_plural($c['days_since'], 'day'),
                '#B23A45',
            ];
        }
        $html .= daily_digest_list($rows, '#F1C9CD', '#F6DFE2', $limit !== null ? daily_digest_more(count($pfOverdue), $limit, 'customers') : null);
    }
    return $html . '</td></tr>';
}

/** PROFITABILITY: one row per account. Items carry 'owners' in the team version. */
function daily_digest_section_profit(array $items, bool $team, ?string $note = null): string
{
    $html = daily_digest_tier('PROFITABILITY', '#B23A45', $team ? 'Agreements across the team, biggest loss first' : 'Your accounts, biggest loss first');
    $html .= '<tr><td style="padding:0 32px;">';
    if ($note !== null) {
        return $html . daily_digest_empty('Paused today: ' . $note . '.') . '</td></tr>';
    }
    if ($items === []) {
        return $html . daily_digest_empty('No agreements losing money, and no jumps in agreement hours.') . '</td></tr>';
    }
    $rows = [];
    foreach (array_slice($items, 0, DAILY_DIGEST_PROFIT_LIMIT) as $i) {
        $why = [];
        if ($i['loss'] !== null) {
            $why[] = 'Agreement cost $' . number_format($i['loss']['cost'], 0) . ' against $' . number_format($i['loss']['revenue'], 0) . ' billed, ' . daily_digest_e($i['loss']['period']);
        }
        if ($i['hours'] !== null) {
            $why[] = daily_digest_e($i['hours']['month']) . ': <b style="color:#8A5A00;">' . number_format($i['hours']['hours'], 1) . ' non-billed agreement hours</b>, ' . $i['hours']['percent'] . '% above the usual ' . number_format($i['hours']['usual'], 1);
        }
        if ($team) {
            $why[] = '<b style="color:#3A4357;">' . daily_digest_e($i['owners'] === [] ? DAILY_DIGEST_NO_COORDINATOR : implode(', ', $i['owners'])) . '</b>';
        }
        $rows[] = [
            daily_digest_link($i['customer_url'], $i['customer_name']),
            implode('<br>', $why),
            $i['loss'] !== null ? '-$' . number_format($i['loss']['amount'], 0) . ' (' . number_format($i['loss']['margin'], 1) . '%)' : '+' . $i['hours']['percent'] . '% hours',
            $i['loss'] !== null ? '#B23A45' : '#8A5A00',
        ];
    }
    $html .= daily_digest_list($rows, '#F1C9CD', '#F6DFE2');
    $more = count($items) - count($rows);
    return $html . '<div style="' . DAILY_DIGEST_FONT . 'font-size:11.5px;color:#5B6478;margin-top:6px;">' . ($more > 0 ? 'And ' . daily_digest_plural($more, 'more account') . '. ' : '') .
        'Completed months only, calculated from ConnectWise records with labor at $90 an hour. See the Billing Recap card on the customer for the full picture.</div></td></tr>';
}

function daily_digest_meeting_when(array $m, string $today): string
{
    $days = daily_digest_days_between($today, $m['meeting_date']);
    $day = $days === 0 ? 'Today · ' . daily_digest_day_date($m['meeting_date']) : ($days === 1 ? 'Tomorrow · ' . daily_digest_day_date($m['meeting_date']) : daily_digest_day_date($m['meeting_date']));
    return $day . ($m['meeting_time'] !== '' ? ' · ' . $m['meeting_time'] : '');
}

/** PREP FOR: meetings with open to-dos. $items are [meeting, owner|null]; $forName = whose to-dos are "yours". */
function daily_digest_section_prep(array $meetings, string $today, bool $team, ?string $forName = null, ?int $limit = null): string
{
    $html = daily_digest_tier('PREP FOR', '#2F5FBF', ($team ? 'Team meetings' : 'Meetings') . ' in the next ' . DAILY_DIGEST_MEETING_DAYS . ' days that have to-dos attached');
    $html .= '<tr><td style="padding:0 32px;">';
    if ($meetings === []) {
        return $html . daily_digest_empty('No upcoming meetings with open to-dos.') . '</td></tr>';
    }
    foreach (array_slice($meetings, 0, $limit ?? count($meetings)) as [$m, $owner]) {
        $when = daily_digest_meeting_when($m, $today) . ($owner !== null ? ' · ' . $owner : '');
        $body = '';
        if ($team) {
            $late = count(array_filter($m['tasks'], static fn (array $t): bool => $t['past_due']));
            $body = daily_digest_plural(count($m['tasks']), 'open to-do') . ($late > 0 ? ', <span style="color:#B23A45;font-weight:700;">' . $late . ' past due</span>' : '');
        } else {
            foreach ($m['tasks'] as $t) {
                $who = ($forName !== null && strcasecmp($t['assigned_to'], $forName) !== 0) ? ' <span style="color:#5B6478;">(' . daily_digest_e($t['assigned_to']) . ')</span>' : '';
                $late = $t['past_due'] ? ' <span style="color:#B23A45;font-weight:700;">past due</span>' : '';
                $body .= '<div>&#9744; ' . daily_digest_e($t['description']) . $who . $late . ' <span style="color:#8A93A3;">·</span> ' . daily_digest_calendar_link('meeting', $t['id']) . '</div>';
            }
        }
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F6FD;border-radius:8px;margin-bottom:10px;border-collapse:separate;"><tr><td style="padding:14px 16px;">' .
            '<div style="' . DAILY_DIGEST_FONT . 'font-size:12px;font-weight:700;color:#2F5FBF;">' . daily_digest_e($when) . '</div>' .
            '<div style="' . DAILY_DIGEST_FONT . 'font-size:15px;font-weight:700;color:#1A2233;margin-top:2px;">' . daily_digest_link($m['customer_url'], $m['customer_name']) . ': ' . daily_digest_e($m['subject']) . '</div>' .
            '<div style="' . DAILY_DIGEST_FONT . 'font-size:13px;line-height:1.7;color:#3A4357;margin-top:6px;">' . $body . '</div>' .
            '</td></tr></table>';
    }
    if ($limit !== null && ($more = daily_digest_more(count($meetings), $limit, 'meetings')) !== null) {
        $html .= '<div style="' . DAILY_DIGEST_FONT . 'font-size:13px;font-weight:700;">' . $more . '</div>';
    }
    return $html . '</td></tr>';
}

/**
 * OPEN TO-DOS: one block per account, the account with the most urgent to-do first. $forName = whose
 * email it is (null = the team version, which names no roles and carries no Add to Outlook links).
 */
function daily_digest_section_open_todos(array $todos, ?string $forName, int $limit): string
{
    $team = $forName === null;
    $html = daily_digest_tier('OPEN TO-DOS', '#3D3F8F', $team ? 'Every open to-do that isn\'t past due, by account' : 'On your accounts or assigned to you, and not listed above');
    $html .= '<tr><td style="padding:0 32px;">';
    if ($todos === []) {
        return $html . daily_digest_empty($team ? 'No other open to-dos.' : 'No other open to-dos on your accounts.') . '</td></tr>';
    }
    $accounts = [];
    foreach (array_slice($todos, 0, $limit) as $t) {
        $accounts[$t['customer_id']][] = $t;
    }
    foreach ($accounts as $items) {
        $roles = $team ? [] : $items[0]['roles'];
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #DFE3EC;border-radius:8px;border-collapse:separate;margin-bottom:10px;">' .
            '<tr><td style="padding:10px 14px;background:#F6F8FB;' . DAILY_DIGEST_FONT . 'font-size:14px;font-weight:700;color:#1A2233;">' . daily_digest_link($items[0]['customer_url'], $items[0]['customer_name']) .
            ($roles !== [] ? ' <span style="font-size:12px;font-weight:400;color:#5B6478;">· you\'re the ' . daily_digest_e(implode(' and ', $roles)) . '</span>' : '') . '</td></tr>';
        foreach ($items as $t) {
            $mine = !$team && strcasecmp($t['assigned_to'], $forName) === 0;
            if ($t['due_date'] === null) {
                $due = 'no due date';
            } elseif ($t['days_late'] > 0) {
                $due = '<span style="color:#B23A45;font-weight:700;">' . daily_digest_plural($t['days_late'], 'day') . ' late</span>';
            } else {
                $due = 'due ' . daily_digest_e(daily_digest_short_date($t['due_date']));
            }
            $html .= '<tr><td style="padding:9px 14px;border-top:1px solid #EDF0F5;">' .
                '<div style="' . DAILY_DIGEST_FONT . 'font-size:13.5px;color:#1A2233;">&#9744; ' . daily_digest_e($t['description']) . '</div>' .
                '<div style="' . DAILY_DIGEST_FONT . 'font-size:12px;color:#5B6478;margin-top:2px;">' .
                ($mine ? '<b style="color:#3A4357;">You</b>' : '<b style="color:#3A4357;">' . daily_digest_e($t['assigned_to']) . '</b>') . ' · ' . $due . ' · ' .
                ($t['source'] === 'general' ? 'General to-do' : 'Meeting: ' . daily_digest_e((string) $t['meeting_subject'])) .
                ($mine ? ' · ' . daily_digest_calendar_link($t['source'], $t['id']) : '') . '</div></td></tr>';
        }
        $html .= '</table>';
    }
    if (($more = daily_digest_more(count($todos), $limit, 'open to-dos')) !== null) {
        $html .= '<div style="' . DAILY_DIGEST_FONT . 'font-size:13px;font-weight:700;">' . $more . '</div>';
    }
    return $html . '</td></tr>';
}

/** NEXT 30 DAYS: check-ins coming due + M365 renewals. $items are [item, owner|null]. */
function daily_digest_section_next(array $upcoming, bool $team, int $m365Window, ?int $limit = null): string
{
    $html = daily_digest_tier('NEXT 30 DAYS', '#8A5A00', 'Check-ins and M365 renewals' . ($team ? ' across the team' : '') . ', soonest first');
    $html .= '<tr><td style="padding:0 32px;">';
    if ($upcoming === []) {
        return $html . daily_digest_empty('No check-ins coming due and no M365 renewals in the next ' . max(DAILY_DIGEST_LOOKAHEAD_DAYS, $m365Window) . ' days.') . '</td></tr>';
    }
    $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-left:2px solid #DFE3EC;">';
    foreach (array_slice($upcoming, 0, $limit ?? count($upcoming)) as [$u, $owner]) {
        $head = daily_digest_short_date($u['date']) . ' · ' . ($u['days_left'] === 0 ? 'today' : daily_digest_plural($u['days_left'], 'day')) . ($owner !== null ? ' · ' . $owner : '');
        if ($u['type'] === 'checkin') {
            $tag = daily_digest_tag('CHECK-IN', '#3D3F8F', '#ECEDF8');
            $detail = 'PeopleFirst check-in due';
        } else {
            $tag = daily_digest_tag('M365', '#4F6B0A', '#EEF5DC');
            $detail = daily_digest_e($u['product']) . ' · ' . daily_digest_e(daily_digest_plural($u['seats'], 'seat'));
            if ($u['cancelling']) {
                $detail .= ' · <span style="color:#B23A45;font-weight:700;">cancelling</span>';
            }
            if ($u['needs_meeting']) {
                $detail .= ' · <span style="color:#8A5A00;font-weight:700;">no meeting booked</span>';
            }
        }
        $html .= '<tr><td style="padding:0 0 14px 18px;">' .
            '<div style="' . DAILY_DIGEST_FONT . 'font-size:12px;font-weight:700;color:#5B6478;">' . daily_digest_e($head) . '</div>' .
            '<div style="' . DAILY_DIGEST_FONT . 'font-size:14px;color:#1A2233;margin-top:3px;">' . $tag . ' <b>' . daily_digest_link($u['customer_url'], $u['customer_name']) . '</b></div>' .
            '<div style="' . DAILY_DIGEST_FONT . 'font-size:12.5px;color:#5B6478;margin-top:2px;">' . $detail . '</div>' .
            '</td></tr>';
    }
    $html .= '</table>';
    if ($limit !== null && ($more = daily_digest_more(count($upcoming), $limit, 'items')) !== null) {
        $html .= '<div style="' . DAILY_DIGEST_FONT . 'font-size:13px;font-weight:700;padding-left:20px;">' . $more . '</div>';
    }
    return $html . '</td></tr>';
}

/** Wraps a body in the shared letterhead. */
function daily_digest_page(string $title, string $dateLine, string $headline, string $body, array $buttons): string
{
    $btnHtml = '';
    foreach ($buttons as $i => [$label, $url]) {
        $style = $i === 0
            ? 'background:#4D7BD6;color:#FFFFFF;border:1px solid #4D7BD6;'
            : 'background:#FFFFFF;color:#2F5FBF;border:1px solid #CFDBF3;';
        $btnHtml .= '<a href="' . daily_digest_e($url) . '" style="display:inline-block;' . $style . 'text-decoration:none;' . DAILY_DIGEST_FONT . 'font-size:14px;font-weight:700;padding:11px 20px;border-radius:8px;margin-right:8px;">' . daily_digest_e($label) . '</a>';
    }

    return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' .
        '<title>' . daily_digest_e($title) . '</title></head>' .
        '<body style="margin:0;padding:0;background:#EEF1F6;">' .
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#EEF1F6;padding:24px 0;"><tr><td align="center">' .
        '<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:640px;max-width:640px;background:#FFFFFF;border:1px solid #DFE3EC;border-radius:10px;">' .

        '<tr><td style="padding:24px 32px 20px 32px;border-bottom:4px solid #4D7BD6;">' .
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' .
        '<td valign="middle"><img src="' . daily_digest_e(DAILY_DIGEST_LOGO_URL) . '" width="160" alt="CodeBlue Technology" style="display:block;width:160px;height:auto;border:0;" /></td>' .
        '<td valign="middle" align="right" style="' . DAILY_DIGEST_FONT . 'font-size:12px;color:#5B6478;">' . daily_digest_e($dateLine) . '</td>' .
        '</tr></table>' .
        '<div style="' . DAILY_DIGEST_FONT . 'font-size:24px;line-height:1.3;font-weight:700;color:#1A2233;margin-top:18px;">' . daily_digest_e($headline) . '</div>' .
        '</td></tr>' .

        $body .

        '<tr><td style="padding:30px 32px 28px 32px;">' . $btnHtml . '</td></tr>' .
        '<tr><td style="padding:16px 32px;background:#F6F8FB;border-top:1px solid #DFE3EC;' . DAILY_DIGEST_FONT . 'font-size:11px;line-height:1.5;color:#5B6478;">' .
        'Sent each weekday morning from Clyde. May include margin figures: please don\'t forward outside CodeBlue. Data from ConnectWise and Sherweb as of the last sync.' .
        '</td></tr>' .
        '</table></td></tr></table></body></html>';
}

/** Pairs each item with an owner label (null = don't show one). */
function daily_digest_tagged(array $items, ?string $owner): array
{
    return array_map(static fn (array $i): array => [$i, $owner], $items);
}

function daily_digest_headline_rep(array $p): string
{
    $n = count($p['profit']);
    if ($n > 0) {
        return daily_digest_headline_rep(['profit' => []] + $p) . ' ' . ($n === 1 ? '1 account needs' : $n . ' accounts need') . ' a look at profitability.';
    }
    $c = daily_digest_counts($p);
    if ($c['account_todos'] > 0) {
        // The Open To-Dos section can hold other people's late to-dos, so only speak for this person's own.
        return $p['first_name'] . ', you have ' . daily_digest_plural($c['today'], 'thing') . ' to clear today, ' . $c['coming'] . ' coming up and ' .
            daily_digest_plural($c['account_todos'], 'other open to-do') . ' to keep an eye on.';
    }
    if ($c['today'] === 0 && $c['coming'] === 0) {
        return $p['first_name'] . ', you\'re all clear today. Nothing past due or coming up.';
    }
    if ($c['today'] === 0) {
        return $p['first_name'] . ', nothing is past due. You have ' . daily_digest_plural($c['coming'], 'thing') . ' coming up.';
    }
    return $p['first_name'] . ', you have ' . daily_digest_plural($c['today'], 'thing') . ' to clear today and ' . $c['coming'] . ' coming up.';
}

/** The sections for one person (their own items). */
function daily_digest_rep_sections(array $p, string $today, int $m365Window): string
{
    return daily_digest_section_do_today(daily_digest_tagged($p['past_due'], null), daily_digest_tagged($p['pf_overdue'], null), false) .
        ($p['profit'] !== [] ? daily_digest_section_profit($p['profit'], false) : '') .
        daily_digest_section_prep(daily_digest_tagged($p['meetings'], null), $today, false, $p['name']) .
        daily_digest_section_open_todos($p['account_todos'], $p['name'], DAILY_DIGEST_OPEN_TODO_LIMIT) .
        daily_digest_section_next(daily_digest_tagged($p['upcoming'], null), false, $m365Window);
}

/** A rep's own email: ['subject', 'html']. */
function daily_digest_rep_email(array $data, string $name): array
{
    $p = $data['people'][$name];
    $c = daily_digest_counts($p);
    $html = daily_digest_page(
        'Daily Digest — CodeBlue Technology',
        'Daily Digest · ' . (new DateTimeImmutable($data['today']))->format('l, F j'),
        daily_digest_headline_rep($p),
        daily_digest_rep_sections($p, $data['today'], $data['m365_window']),
        [['Open my to-dos', DAILY_DIGEST_PORTAL_URL . '/relationships/index.html?view=rep-todos'], ['Relationships Hub', DAILY_DIGEST_PORTAL_URL . '/relationships/']]
    );
    $subject = 'Daily Digest: ' . ($c['today'] > 0 ? daily_digest_plural($c['today'], 'item') . ' to clear today' : 'nothing past due') . ' · ' . daily_digest_day_date($data['today']);
    return ['subject' => $subject, 'html' => $html];
}

/** Flattens one list across the team, each item tagged with its owner. */
function daily_digest_team_list(array $people, string $key): array
{
    $out = [];
    foreach ($people as $name => $p) {
        foreach ($p[$key] as $item) {
            $out[] = [$item, $name];
        }
    }
    return $out;
}

/** The oversight (team) email for one admin: ['subject', 'html']. */
function daily_digest_oversight_email(array $data, string $name, int $limit = 5): array
{
    $today = $data['today'];
    $people = $data['people'];
    $me = $people[$name];

    // Team lists. A meeting several reps share shows once in the team view.
    $pastDue = daily_digest_team_list($people, 'past_due');
    usort($pastDue, static fn (array $a, array $b): int => $b[0]['days_late'] <=> $a[0]['days_late']);
    $pf = [];
    foreach (daily_digest_team_list($people, 'pf_overdue') as [$c, $owner]) {
        $k = $c['customer_name'];
        if (isset($pf[$k])) {
            $pf[$k][1] .= ', ' . $owner;
        } else {
            $pf[$k] = [$c, $owner];
        }
    }
    $pf = array_values($pf);
    usort($pf, static fn (array $a, array $b): int => ($b[0]['days_since'] ?? PHP_INT_MAX) <=> ($a[0]['days_since'] ?? PHP_INT_MAX));
    $meetings = [];
    foreach (daily_digest_team_list($people, 'meetings') as [$m, $owner]) {
        $k = $m['meeting_date'] . '|' . $m['meeting_time'] . '|' . $m['customer_name'] . '|' . $m['subject'];
        if (isset($meetings[$k])) {
            $meetings[$k][1] .= ', ' . $owner;
        } else {
            $meetings[$k] = [$m, $owner];
        }
    }
    $meetings = array_values($meetings);
    usort($meetings, static fn (array $a, array $b): int => [$a[0]['meeting_date'], $a[0]['meeting_time']] <=> [$b[0]['meeting_date'], $b[0]['meeting_time']]);
    $upcoming = [];
    foreach (daily_digest_team_list($people, 'upcoming') as [$u, $owner]) {
        $k = $u['type'] . '|' . $u['customer_name'] . '|' . $u['date'];
        if (isset($upcoming[$k])) {
            $upcoming[$k][1] .= ', ' . $owner;
        } else {
            $upcoming[$k] = [$u, $owner];
        }
    }
    $upcoming = array_values($upcoming);
    usort($upcoming, static fn (array $a, array $b): int => [$a[0]['date'], $a[0]['customer_name']] <=> [$b[0]['date'], $b[0]['customer_name']]);

    $teamToday = count($pastDue) + count($pf);
    $teamComing = count($meetings) + count($upcoming);

    // Scoreboard: roster reps first (roster order), then anyone else who owns something, most overdue
    // highlighted. Non-roster rows (a coordinator not on the roster, "No coordinator") are marked.
    $rows = [];
    foreach ($people as $n => $p) {
        $rows[$n] = daily_digest_counts($p);
    }
    $worst = null;
    $worstScore = 0;
    foreach ($rows as $n => $c) {
        if ($c['today'] > $worstScore) {
            $worstScore = $c['today'];
            $worst = $n;
        }
    }
    $th = static fn (string $t, string $align = 'right'): string =>
        '<th align="' . $align . '" style="padding:9px 8px;background:#F6F8FB;border-bottom:1px solid #DFE3EC;' . DAILY_DIGEST_FONT . 'font-size:10.5px;font-weight:700;color:#5B6478;text-transform:uppercase;letter-spacing:.03em;line-height:1.3;">' . $t . '</th>';
    $td = static fn (int $v, bool $warn, string $bg): string =>
        '<td align="right" style="padding:10px 8px;border-bottom:1px solid #EDF0F5;background:' . $bg . ';' . DAILY_DIGEST_FONT . 'font-size:13px;' .
        ($v > 0 && $warn ? 'color:#B23A45;font-weight:700;' : ($v === 0 ? 'color:#8A93A3;' : 'color:#1A2233;')) . '">' . $v . '</td>';
    $board = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #DFE3EC;border-radius:8px;border-collapse:separate;">' .
        '<tr>' . $th('Rep', 'left') . $th('Past-due to-dos') . $th('PF ' . DAILY_DIGEST_CHECKIN_DAYS . '+ days') . $th('Meetings w/ to-dos') . $th('Other open to-dos') . $th('Check-ins due ≤30d') . $th('M365 ≤' . $data['m365_window'] . 'd') . '</tr>';
    $tot = ['past_due' => 0, 'pf_overdue' => 0, 'meetings' => 0, 'account_todos' => 0, 'checkins_due' => 0, 'm365' => 0];
    foreach ($rows as $n => $c) {
        $bg = $n === $worst ? '#FDF3F4' : '#FFFFFF';
        $label = daily_digest_e($n) . (!$people[$n]['is_recipient'] ? ' <span style="font-weight:400;color:#5B6478;">(not emailed)</span>' : '');
        $board .= '<tr><td style="padding:10px 8px;border-bottom:1px solid #EDF0F5;background:' . $bg . ';' . DAILY_DIGEST_FONT . 'font-size:13px;font-weight:700;color:#1A2233;">' . $label . '</td>' .
            $td($c['past_due'], true, $bg) . $td($c['pf_overdue'], true, $bg) . $td($c['meetings'], false, $bg) . $td($c['account_todos'], false, $bg) . $td($c['checkins_due'], false, $bg) . $td($c['m365'], false, $bg) . '</tr>';
        foreach ($tot as $k => $_) {
            $tot[$k] += $c[$k];
        }
    }
    $board .= '<tr><td style="padding:10px 8px;background:#F6F8FB;' . DAILY_DIGEST_FONT . 'font-size:13px;font-weight:700;color:#1A2233;">Total</td>';
    foreach ($tot as $v) {
        $board .= '<td align="right" style="padding:10px 8px;background:#F6F8FB;' . DAILY_DIGEST_FONT . 'font-size:13px;font-weight:700;color:#1A2233;">' . $v . '</td>';
    }
    $board .= '</tr></table>';
    $boardNote = 'Totals count each rep\'s items; a to-do or customer that several people share counts for each of them. Lists below show each item once.';

    $body = '<tr><td style="padding:24px 32px 0 32px;">' . daily_digest_subhead('Team scoreboard') . $board .
        '<div style="' . DAILY_DIGEST_FONT . 'font-size:11.5px;color:#5B6478;margin-top:6px;">' . daily_digest_e($boardNote) . '</div></td></tr>' .
        daily_digest_section_do_today($pastDue, $pf, true, $limit) .
        daily_digest_section_profit($data['profit'], true, $data['profit_note']) .
        daily_digest_section_prep($meetings, $today, true, null, $limit) .
        daily_digest_section_open_todos($data['open_todos'], null, $limit * 3) .
        daily_digest_section_next($upcoming, true, $data['m365_window'], $limit) .
        '<tr><td style="padding:34px 32px 0 32px;"><div style="border-top:2px solid #1A2233;padding-top:16px;' . DAILY_DIGEST_FONT . 'font-size:18px;font-weight:700;color:#1A2233;">Your own items</div>' .
        '<div style="' . DAILY_DIGEST_FONT . 'font-size:13px;color:#5B6478;margin-top:4px;">' . daily_digest_e(daily_digest_headline_rep($me)) . '</div></td></tr>' .
        (daily_digest_counts($me)['today'] + daily_digest_counts($me)['coming'] + daily_digest_counts($me)['account_todos'] + count($me['profit']) > 0 ? daily_digest_rep_sections($me, $today, $data['m365_window']) : '');

    $headline = $me['first_name'] . ', the team has ' . daily_digest_plural($teamToday, 'thing') . ' to clear today and ' . $teamComing . ' coming up.';
    $html = daily_digest_page(
        'Team Digest — CodeBlue Technology',
        'Team Digest · ' . (new DateTimeImmutable($today))->format('l, F j'),
        $headline,
        $body,
        [['Relationships Hub', DAILY_DIGEST_PORTAL_URL . '/relationships/'], ['Open my to-dos', DAILY_DIGEST_PORTAL_URL . '/relationships/index.html?view=rep-todos']]
    );
    $subject = 'Team Digest: ' . daily_digest_plural($teamToday, 'item') . ' to clear today · ' . daily_digest_day_date($today);
    return ['subject' => $subject, 'html' => $html];
}

/** The right email for a recipient: the team version for oversight admins, the rep version otherwise. */
function daily_digest_email_for(array $data, string $name): array
{
    $p = $data['people'][$name] ?? null;
    if ($p === null) {
        throw new InvalidArgumentException("No digest for \"$name\".");
    }
    return $p['oversight'] ? daily_digest_oversight_email($data, $name) : daily_digest_rep_email($data, $name);
}

/* ------------------------------------------------------------------ sending */

/** [GraphMailer, from display name] from mail/mail-config.php. Throws if mail isn't configured. */
function daily_digest_mailer(): array
{
    $configPath = __DIR__ . '/../../mail/mail-config.php';
    if (!is_file($configPath)) {
        throw new RuntimeException('Mail is not configured on this server (mail/mail-config.php is missing).');
    }
    $config = require $configPath;
    require_once __DIR__ . '/../../mail/graph-mailer.php';
    $mailer = new GraphMailer(
        tenantId: (string) $config['tenant_id'],
        clientId: (string) $config['client_id'],
        clientSecret: (string) $config['client_secret'],
        senderUserId: (string) $config['sender'],
    );
    return [$mailer, (string) ($config['from_name'] ?? 'Solutions Hub')];
}

/**
 * Sends today's digest to every recipient -- shared by the morning cron (daily-digest-cron.php) and
 * Michael's "Send Briefing" button in Relationships (daily-digest.php?action=send_all).
 *
 * $mailer: anything with GraphMailer's send() (null only with dry_run). $opts:
 *   dry_run  bool      build everything, send nothing
 *   force    bool      also send to people who already got today's
 *   only     string[]  limit to these emails (lower case)
 *   to       ?string   send every email to this address instead (testing; not logged)
 *   on_line  ?callable called with ($status, $name, $email, $kind, $subjectOrError) as each one finishes
 * Returns ['sent' => n, 'skipped' => n, 'failed' => n, 'results' => [{name, email, kind, status, subject, error}]].
 * Each recipient is logged in daily_digest_log (except dry runs and --to), so a second run the same day
 * only reaches those not yet sent unless force is set.
 */
function daily_digest_send_all(PDO $pdo, array $data, ?object $mailer, string $fromName, array $opts = []): array
{
    $dryRun = !empty($opts['dry_run']);
    $force = !empty($opts['force']);
    $only = array_map('strtolower', (array) ($opts['only'] ?? []));
    $redirectTo = isset($opts['to']) && trim((string) $opts['to']) !== '' ? trim((string) $opts['to']) : null;
    $onLine = $opts['on_line'] ?? null;
    $today = $data['today'];

    $already = $pdo->prepare("SELECT 1 FROM daily_digest_log WHERE digest_date = :d AND lower(recipient_email) = :e AND status = 'sent'");
    $log = $pdo->prepare(
        'INSERT INTO daily_digest_log (digest_date, recipient_email, recipient_name, kind, status, error, subject, sent_at)
         VALUES (:d, :e, :n, :k, :s, :err, :subj, datetime(\'now\'))
         ON CONFLICT(digest_date, recipient_email) DO UPDATE SET
           recipient_name = excluded.recipient_name, kind = excluded.kind, status = excluded.status,
           error = excluded.error, subject = excluded.subject, sent_at = excluded.sent_at'
    );

    $out = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'results' => []];
    foreach ($data['recipients'] as $name => $r) {
        $email = strtolower($r['email']);
        if ($only !== [] && !in_array($email, $only, true)) {
            continue;
        }
        $kind = $r['oversight'] ? 'oversight' : 'rep';
        $result = ['name' => $name, 'email' => $email, 'kind' => $kind, 'status' => '', 'subject' => null, 'error' => null];

        if (!$force && $redirectTo === null && !$dryRun) {
            $already->execute([':d' => $today, ':e' => $email]);
            if ($already->fetchColumn()) {
                $result['status'] = 'skipped';
                $out['skipped']++;
                $out['results'][] = $result;
                if ($onLine) { $onLine('skipped', $name, $email, $kind, 'already sent today'); }
                continue;
            }
        }
        try {
            $mail = daily_digest_email_for($data, $name);
            $subject = str_replace(["\r", "\n"], ' ', $mail['subject']);
            $result['subject'] = $subject;
            if ($dryRun) {
                $result['status'] = 'dry_run';
                $out['results'][] = $result;
                if ($onLine) { $onLine('dry_run', $name, $email, $kind, $subject); }
                continue;
            }
            $mailer->send($redirectTo ?? $r['email'], $subject, $mail['html'], null, $fromName, true);
            if ($redirectTo === null) {
                $log->execute([':d' => $today, ':e' => $email, ':n' => $name, ':k' => $kind, ':s' => 'sent', ':err' => null, ':subj' => $subject]);
            }
            $result['status'] = 'sent';
            $out['sent']++;
            if ($onLine) { $onLine('sent', $name, $redirectTo ?? $email, $kind, $subject); }
        } catch (Throwable $e) {
            $result['status'] = 'failed';
            $result['error'] = $e->getMessage();
            $out['failed']++;
            if ($redirectTo === null && !$dryRun) {
                $log->execute([':d' => $today, ':e' => $email, ':n' => $name, ':k' => $kind, ':s' => 'failed', ':err' => mb_substr($e->getMessage(), 0, 1000), ':subj' => null]);
            }
            if ($onLine) { $onLine('failed', $name, $email, $kind, $e->getMessage()); }
        }
        $out['results'][] = $result;
    }
    return $out;
}

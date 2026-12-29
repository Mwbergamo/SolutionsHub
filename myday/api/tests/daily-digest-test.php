<?php
// CLI-only: php myday/api/tests/daily-digest-test.php
//
// Covers the 2026-12-17 Daily Digest email (daily-digest-core.php) against a throwaway in-memory
// database (the live relationships.sqlite is never opened): past-due to-dos from both to-do tables,
// meetings in the next 7 days with open to-dos (owner by logger / assignee / internal invitee;
// cancelled and empty meetings skipped), the PeopleFirst 90-day rule and its 30-day "coming due"
// window, M365 renewals from Sherweb, Client Coordinator matching (name, identifier, not on the
// roster, none), sorting, and that both email versions render with the right content.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../daily-digest-core.php';

$fails = 0;
function check(string $label, $got, $want): void {
    global $fails;
    if ($got !== $want) { $fails++; echo "FAIL $label\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
    else echo "ok   $label\n";
}

$today = '2026-12-17'; // a Thursday
$GLOBALS['daily_digest_today'] = $today;
$GLOBALS['relationships_sherweb_today'] = $today;

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
relationships_migrate($pdo);
relationships_migrate($pdo); // idempotent
$pdo->exec('DELETE FROM customers');

$addCust = $pdo->prepare('INSERT INTO customers (id, name, is_mock, connectwise_id, is_peoplefirst, last_client_checkin_at, coordinator_name, coordinator_identifier)
                          VALUES (:id, :n, 0, :cw, :pf, :last, :cn, :ci)');
foreach ([
    [1, 'Northgate Builders', '101', 0, null, 'Jake Bradshaw', 'jbradshaw'],
    [2, 'Crescent Insurance', '102', 1, '2026-08-04 14:00:00', 'Jake Bradshaw', 'jbradshaw'],     // 135 days -> overdue
    [3, 'Oak and Main Realty', '103', 1, '2026-09-24', 'Casey M.', 'cmayes'],                    // 84 days -> due Dec 23 (by identifier)
    [4, 'Pinecrest Vet', '104', 1, '2026-12-01', 'Jake Bradshaw', 'jbradshaw'],                  // 16 days -> fine
    [5, 'Never Checked LLC', '105', 1, null, null, null],                                         // never -> overdue, no coordinator
    [6, 'Outside Rep Co', '106', 1, '2026-09-01', 'Pat Outside', 'poutside'],                    // 107 days -> overdue, not on roster
    [7, 'Summit Ridge CPA', '107', 0, null, 'Jake Bradshaw, Claire Hayden', 'jbradshaw, chayden'],
    [8, 'Edge Case Inc', '108', 1, '2026-09-18', 'Jake Bradshaw', 'jbradshaw'],                  // 90 days exactly -> overdue
    [9, 'Window Edge', '109', 1, '2026-10-18', 'Jake Bradshaw', 'jbradshaw'],                    // 60 days -> due in 30
    [10, 'Too Early', '110', 1, '2026-10-19', 'Jake Bradshaw', 'jbradshaw'],                     // 59 days -> not yet
] as [$id, $n, $cw, $pf, $last, $cn, $ci]) {
    $addCust->execute([':id' => $id, ':n' => $n, ':cw' => $cw, ':pf' => $pf, ':last' => $last, ':cn' => $cn, ':ci' => $ci]);
}
$pdo->exec("UPDATE customers SET cw_bucket = 'excluded' WHERE id = 10");

// General to-dos
$addGt = $pdo->prepare('INSERT INTO general_todos (customer_id, description, assigned_to_name, created_by_name, due_date, completed_at, removed_at) VALUES (:c, :d, :a, \'x\', :due, :done, :rm)');
$addGt->execute([':c' => 1, ':d' => 'Send revised firewall quote', ':a' => 'Jake Bradshaw', ':due' => '2026-12-11', ':done' => null, ':rm' => null]);
$addGt->execute([':c' => 1, ':d' => 'Done already', ':a' => 'Jake Bradshaw', ':due' => '2026-12-01', ':done' => '2026-12-02', ':rm' => null]);
$addGt->execute([':c' => 1, ':d' => 'Removed', ':a' => 'Jake Bradshaw', ':due' => '2026-12-01', ':done' => null, ':rm' => '2026-12-02']);
$addGt->execute([':c' => 1, ':d' => 'Due today', ':a' => 'Jake Bradshaw', ':due' => $today, ':done' => null, ':rm' => null]);
$addGt->execute([':c' => 1, ':d' => 'No date', ':a' => 'Jake Bradshaw', ':due' => null, ':done' => null, ':rm' => null]);
$addGt->execute([':c' => 2, ':d' => 'Call back about printer', ':a' => 'Claire Hayden', ':due' => '2026-12-16', ':done' => null, ':rm' => null]);

// Meetings
$addM = $pdo->prepare('INSERT INTO customer_meetings (id, customer_id, subject, meeting_date, meeting_time, logged_by_name, cancelled_at) VALUES (:id, :c, :s, :d, :t, :by, :x)');
$addM->execute([':id' => 1, ':c' => 7, ':s' => 'Quarterly business review', ':d' => '2026-12-18', ':t' => '10:00', ':by' => 'Jake Bradshaw', ':x' => null]);
$pdo->exec("UPDATE customer_meetings SET created_at = '2026-11-01 09:00:00' WHERE id = 1"); // logged before the renewal window
$addM->execute([':id' => 2, ':c' => 1, ':s' => 'Phone needs meeting', ':d' => '2026-12-21', ':t' => '14:00', ':by' => 'Walter Drew', ':x' => null]);
$addM->execute([':id' => 3, ':c' => 1, ':s' => 'Cancelled one', ':d' => '2026-12-19', ':t' => null, ':by' => 'Jake Bradshaw', ':x' => '2026-12-10']);
$addM->execute([':id' => 4, ':c' => 1, ':s' => 'Too far out', ':d' => '2026-12-28', ':t' => null, ':by' => 'Jake Bradshaw', ':x' => null]);
$addM->execute([':id' => 5, ':c' => 1, ':s' => 'No open to-dos', ':d' => '2026-12-20', ':t' => null, ':by' => 'Jake Bradshaw', ':x' => null]);
$addM->execute([':id' => 6, ':c' => 2, ':s' => 'Old meeting', ':d' => '2026-12-01', ':t' => null, ':by' => 'Jake Bradshaw', ':x' => null]);
$addM->execute([':id' => 7, ':c' => 2, ':s' => 'Invite only', ':d' => '2026-12-22', ':t' => '09:30', ':by' => 'Walter Drew', ':x' => null]);
$addT = $pdo->prepare('INSERT INTO meeting_tasks (meeting_id, customer_id, description, assigned_to_name, created_by_name, due_date, completed_at) VALUES (:m, :c, :d, :a, \'x\', :due, :done)');
$addT->execute([':m' => 1, ':c' => 7, ':d' => 'Pull ticket trends', ':a' => 'Jake Bradshaw', ':due' => null, ':done' => null]);
$addT->execute([':m' => 1, ':c' => 7, ':d' => 'Bring M365 options', ':a' => 'Claire Hayden', ':due' => null, ':done' => null]);
$addT->execute([':m' => 2, ':c' => 1, ':d' => 'Finish call questionnaire', ':a' => 'Jake Bradshaw', ':due' => '2026-12-14', ':done' => null]);
$addT->execute([':m' => 3, ':c' => 1, ':d' => 'On a cancelled meeting', ':a' => 'Jake Bradshaw', ':due' => '2026-12-01', ':done' => null]);
$addT->execute([':m' => 4, ':c' => 1, ':d' => 'Later', ':a' => 'Jake Bradshaw', ':due' => null, ':done' => null]);
$addT->execute([':m' => 5, ':c' => 1, ':d' => 'Completed', ':a' => 'Jake Bradshaw', ':due' => null, ':done' => '2026-12-10']);
$addT->execute([':m' => 7, ':c' => 2, ':d' => 'Review tickets', ':a' => 'Walter Drew', ':due' => null, ':done' => null]);
$pdo->exec("INSERT INTO meeting_attendees (meeting_id, email, name, is_internal) VALUES (7, 'chayden@codebluetechnology.com', 'Claire', 1)");

// Sherweb renewals: Summit Ridge (matched, 12 days, needs meeting), Northgate (23 days), one Monthly (ignored)
$pdo->exec("INSERT INTO sherweb_customers (sherweb_id, display_name, customer_id, match_method) VALUES ('sw1', 'Summit Ridge CPA', 7, 'name'), ('sw2', 'Northgate Builders', 1, 'name')");
$pdo->exec("INSERT INTO sherweb_subscriptions (id, sherweb_customer_id, product_name, quantity, term_type, term_end_date, auto_renew, is_microsoft) VALUES
    ('s1', 'sw1', 'Microsoft 365 Business Premium', 18, 'Annual', '2026-12-29', 1, 1),
    ('s2', 'sw1', 'Exchange Online Plan 1', 3, 'Annual', '2027-01-05', 0, 1),
    ('s3', 'sw2', 'Microsoft 365 Business Standard', 9, 'Annual', '2027-01-09', 1, 1),
    ('s4', 'sw2', 'Monthly thing', 2, 'Monthly', '2026-12-20', 1, 1)");
// Northgate already has a meeting logged inside the window
$pdo->exec("INSERT INTO customer_meetings (customer_id, subject, meeting_date, logged_by_name, created_at) VALUES (1, 'Renewal chat', '2027-01-02', 'Jake Bradshaw', '2026-12-15 10:00:00')");

// Territories: Chester manages Northgate's and Crescent's, someone off the roster manages Summit Ridge's
$pdo->exec('DELETE FROM crc_territory_reps');
$pdo->exec("INSERT INTO crc_territory_reps (email, territory_name) VALUES ('csienko@codebluetechnology.com', 'Chester Accounts'), ('apatel@codebluetechnology.com', 'Anita Accounts')");
$pdo->exec("INSERT INTO cw_members (cw_member_id, identifier, name, email, synced_at) VALUES (10, 'APatel', 'Anita Patel', 'APatel@codebluetechnology.com', '2026-12-17')");
$pdo->exec("UPDATE customers SET territory_name = 'Chester Accounts' WHERE id IN (1, 2)");
$pdo->exec("UPDATE customers SET territory_name = 'Anita Accounts' WHERE id = 7");

// Billing Recap cache: empty for now, so the profitability alerts are paused
$recap = new PDO('sqlite::memory:');
$recap->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
finance_recap_migrate($recap);
$GLOBALS['daily_digest_recap_pdo'] = $recap;

$data = daily_digest_build($pdo, $today);
$jake = $data['people']['Jake Bradshaw'];
$claire = $data['people']['Claire Hayden'];
$casey = $data['people']['Casey Mayes'];

// Recipients
check('roster is the recipient list', array_keys($data['recipients']), relationships_todo_roster());
check('Michael gets the oversight version', $data['recipients']['Michael Bergamo']['oversight'], true);
check('reps do not', $data['recipients']['Jake Bradshaw']['oversight'], false);

// Past due
check('Jake past due: open, dated, before today, both tables, oldest first',
    array_column($jake['past_due'], 'description'), ['Send revised firewall quote', 'Finish call questionnaire']);
check('days late', array_column($jake['past_due'], 'days_late'), [6, 3]);
check('customer link uses the ConnectWise id', $jake['past_due'][0]['customer_url'], 'https://portal.codebluetechnology.com/relationships/?cw_company=101');
check('Claire past due', array_column($claire['past_due'], 'description'), ['Call back about printer']);

// Meetings
check('Jake meetings: logged-by + assigned, 7-day window, open to-dos, not cancelled',
    array_column($jake['meetings'], 'subject'), ['Quarterly business review', 'Phone needs meeting']);
check('meeting clock time', $jake['meetings'][0]['meeting_time'], '10:00 AM');
check('meeting task past-due flag', $jake['meetings'][1]['tasks'][0]['past_due'], true);
check('Claire: assignee on one, internal invitee on another', array_column($claire['meetings'], 'subject'), ['Quarterly business review', 'Invite only']);
check('Walter: logged both', array_column($data['people']['Walter Drew']['meetings'], 'subject'), ['Phone needs meeting', 'Invite only']);

// PeopleFirst
check('Jake PF overdue: 90+ days incl. exactly 90', array_column($jake['pf_overdue'], 'customer_name'), ['Crescent Insurance', 'Edge Case Inc']);
check('days since', array_column($jake['pf_overdue'], 'days_since'), [135, 90]);
check('coordinator matched by identifier -> Casey Mayes', array_column($casey['upcoming'], 'customer_name'), ['Oak and Main Realty']);
check('check-in due date + days left', [$casey['upcoming'][0]['date'], $casey['upcoming'][0]['days_left']], ['2026-12-23', 6]);
check('never logged -> No coordinator bucket', array_column($data['people'][DAILY_DIGEST_NO_COORDINATOR]['pf_overdue'], 'days_since'), [null]);
check('non-roster coordinator kept for oversight', [$data['people']['Pat Outside']['is_recipient'], count($data['people']['Pat Outside']['pf_overdue'])], [false, 1]);
check('excluded customer skipped', in_array('Too Early', array_column($jake['upcoming'], 'customer_name'), true), false);

// Upcoming (check-ins + M365), merged and sorted
check('Jake upcoming, soonest first', array_map(static fn ($u) => $u['type'] . ':' . $u['customer_name'], $jake['upcoming']),
    ['m365:Summit Ridge CPA', 'm365:Northgate Builders', 'checkin:Window Edge']);
$summit = $jake['upcoming'][0];
check('M365 card details', [$summit['product'], $summit['seats'], $summit['cancelling'], $summit['needs_meeting'], $summit['days_left']],
    ['Microsoft 365 Business Premium + 1 more', 21, true, true, 12]);
check('meeting already logged clears "no meeting booked"', $jake['upcoming'][1]['needs_meeting'], false);
check('shared coordinator: Claire sees Summit Ridge too', array_column($claire['upcoming'], 'customer_name'), ['Summit Ridge CPA']);

// Open to-dos by account (2026-12-28): CRC + territory manager + assignee, nothing already listed above
$desc = static fn (string $n): array => array_column($data['people'][$n]['account_todos'], 'description');
check('Jake (CRC): the rest of his accounts, dated first, incl. one assigned to someone else', $desc('Jake Bradshaw'),
    ['Call back about printer', 'Due today', 'Review tickets', 'No date', 'Later']);
check('Chester (territory manager): everything open on his accounts, general and meeting', $desc('Chester Sienko'),
    ['Send revised firewall quote', 'Finish call questionnaire', 'Call back about printer', 'Due today', 'Review tickets', 'No date', 'Later']);
check('done, removed and cancelled-meeting to-dos left out', array_intersect(['Done already', 'Removed', 'Completed', 'On a cancelled meeting'], $desc('Chester Sienko')), []);
check('roles', [$data['people']['Jake Bradshaw']['account_todos'][0]['roles'], $data['people']['Chester Sienko']['account_todos'][0]['roles']], [['CRC'], ['territory manager']]);
check('territory manager off the roster: named from ConnectWise, team version only', [$desc('Anita Patel'), $data['people']['Anita Patel']['is_recipient']], [['Pull ticket trends', 'Bring M365 options'], false]);
check('nothing for someone with no accounts or to-dos', $desc('Moe Okeilli'), []);
check('team list: each open to-do once, past-due ones excluded', array_column($data['open_todos'], 'description'),
    ['Due today', 'Review tickets', 'No date', 'Later', 'Pull ticket trends', 'Bring M365 options']);

// Counts / headline
$c = daily_digest_counts($jake);
check('Jake counts', [$c['past_due'], $c['pf_overdue'], $c['meetings'], $c['checkins_due'], $c['m365'], $c['today'], $c['coming']], [2, 2, 2, 1, 2, 4, 5]);
check('headline', daily_digest_headline_rep($jake), 'Jake, you have 4 things to clear today, 5 coming up and 5 other open to-dos to keep an eye on.');
check('empty headline', daily_digest_headline_rep($data['people']['Moe Okeilli']), 'Moe, you\'re all clear today. Nothing past due or coming up.');

// Rendering
$rep = daily_digest_email_for($data, 'Jake Bradshaw');
check('rep subject', $rep['subject'], 'Daily Digest: 4 items to clear today · Thu, Dec 17');
foreach (['DO TODAY', 'PREP FOR', 'OPEN TO-DOS', 're the CRC', 'General to-do', 'Meeting: Too far out', '1 day late', 'NEXT 30 DAYS', 'Send revised firewall quote', '6 days late', 'Crescent Insurance', '135 days',
          'Pull ticket trends', '(Claire Hayden)', 'no meeting booked', 'cancelling', 'Window Edge'] as $needle) {
    check("rep html has \"$needle\"", str_contains($rep['html'], htmlspecialchars($needle, ENT_QUOTES, 'UTF-8')), true);
}
check('past-due item keeps its source and id', [$jake['past_due'][0]['source'], $jake['past_due'][1]['source']], ['general', 'meeting']);
check('Add to Outlook link per past-due to-do', str_contains($rep['html'], 'view=rep-todos&amp;add_to_outlook=general%3A' . $jake['past_due'][0]['id']), true);
check('Add to Outlook link per meeting to-do', substr_count($rep['html'], 'add_to_outlook=meeting%3A'), 5); // questionnaire past-due row + its meeting line + 2 QBR tasks + his own open to-do ('Later')
check('rep html has no team scoreboard', str_contains($rep['html'], 'Team scoreboard'), false);
check('Tomorrow label uses the meeting date', str_contains($rep['html'], 'Tomorrow · Fri, Dec 18'), true);

$empty = daily_digest_email_for($data, 'Moe Okeilli');
check('empty rep still renders with empty states', [str_contains($empty['html'], 'Nothing past due.'), str_contains($empty['html'], 'No upcoming meetings')], [true, true]);

$team = daily_digest_email_for($data, 'Michael Bergamo');
check('team subject', $team['subject'], 'Team Digest: 7 items to clear today · Thu, Dec 17');
foreach (['Team scoreboard', 'OPEN TO-DOS', 'Other open to-dos', 'Pat Outside', '(not emailed)', DAILY_DIGEST_NO_COORDINATOR, 'Your own items', 'Claire Hayden, Jake Bradshaw'] as $needle) {
    check("team html has \"$needle\"", str_contains($team['html'], htmlspecialchars($needle, ENT_QUOTES, 'UTF-8')), true);
}
check('team lists carry no Add to Outlook links (Michael has none of his own)', str_contains($team['html'], 'add_to_outlook='), false);
check('team list limits + see-all link', str_contains(daily_digest_oversight_email($data, 'Michael Bergamo', 1)['html'], 'See all 3 past-due to-dos'), true);

// Profitability alerts (2026-12-28)
check('no recap yet: paused in the team version, left out of a rep\'s', [str_contains($team['html'], 'Paused today: the Billing Recap has not finished its first sync.'), str_contains($rep['html'], 'PROFITABILITY')], [true, false]);
$recap->exec("INSERT INTO sync_jobs (month, part, status, synced_at) VALUES ('2026-11', 'time', 'done', datetime('now'))");
$inv = $recap->prepare("INSERT INTO invoices (id, month, invoice_date, cw_company_id, type, apply_to_type, total, subtotal) VALUES (?, ?, ?, ?, 'agreement', 'agreement', ?, ?)");
$time = $recap->prepare("INSERT INTO time_entries (id, month, entry_date, cw_company_id, status, billable_option, actual_hours, wip_hours, invoice_hours, agreement_hours, hourly_cost, agreement_id) VALUES (?, ?, ?, ?, 'billedagreement', 'billable', ?, ?, ?, ?, ?, 9)");
$n = 0;
$bill = static function (int $co, string $m, float $amt) use ($inv, &$n): void { $inv->execute([++$n, $m, "$m-01", $co, $amt, $amt]); };
$work = static function (int $co, string $m, float $h, float $rate) use ($time, &$n): void { $time->execute([++$n, $m, "$m-05", $co, $h, $h, $h, $h, $rate]); };
foreach (['2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $m) {
    $bill(101, $m, 1000); $work(101, $m, 12, 100);                                     // 12h at $90: loses $80 a month, steady hours
    $bill(102, $m, 9000); $work(102, $m, $m === '2026-11' ? 30 : 20, 100);             // profitable, hours +50%
    $bill(103, $m, 9000); $work(103, $m, $m === '2026-11' ? 4 : 2, 100);               // doubled, but only 2 hours more
    $work(107, $m, 10, 100);                                                           // billed once a year, below
}
$bill(107, '2025-12', 20000);
$bill(101, '2026-12', 50000);                                                          // this month never counts
$pdo->exec("UPDATE customers SET billing_cadence = 'annual' WHERE id = 7");
$a1 = finance_recap_alerts($recap, 101, false, $today);
check('losing money: Jan to last month, current month ignored', $a1, ['loss' => ['period' => '2026 through Nov', 'revenue' => 11000.0, 'cost' => 11880.0, 'amount' => 880.0, 'margin' => -8.0], 'hours' => null]);
check('hours climbing', finance_recap_alerts($recap, 102, false, $today), ['loss' => null, 'hours' => ['month' => 'November', 'hours' => 30.0, 'usual' => 20.0, 'percent' => 50]]);
check('small jump, and a yearly-billed customer: no alert', [finance_recap_alerts($recap, 103, false, $today), finance_recap_alerts($recap, 107, true, $today)], [null, null]);
$bill(101, '2026-12', -50000);
check('January looks at all of last year', finance_recap_alerts($recap, 101, false, '2027-01-04')['loss']['period'], 'all of 2026');
$pdo->exec("INSERT INTO customers (id, name, is_mock, connectwise_id) VALUES (50, 'CodeBlue Technology, LLC.', 0, '250')");
$bill(250, '2026-03', 1); $work(250, '2026-03', 500, 100);
$data = daily_digest_build($pdo, $today);
check('our own company is never an alert', in_array('CodeBlue Technology, LLC.', array_column($data['profit'], 'customer_name'), true), false);
check('go to the CRC and the territory manager, biggest loss first', [array_column($data['people']['Jake Bradshaw']['profit'], 'customer_name'), array_column($data['people']['Chester Sienko']['profit'], 'customer_name'), $data['people']['Claire Hayden']['profit']],
    [['Northgate Builders', 'Crescent Insurance'], ['Northgate Builders', 'Crescent Insurance'], []]);
$rep = daily_digest_email_for($data, 'Jake Bradshaw');
$team = daily_digest_email_for($data, 'Michael Bergamo');
foreach (['PROFITABILITY', '-$880 (-8.0%)', 'Agreement cost $11,880 against $11,000 billed, 2026 through Nov', '30.0 non-billed agreement hours', '2 accounts need a look at profitability.'] as $needle) {
    check("rep html has \"$needle\"", str_contains($rep['html'], $needle), true);
}
check('team version names who has the account', str_contains($team['html'], 'Jake Bradshaw, Chester Sienko'), true);
$GLOBALS['daily_digest_recap_pdo'] = new PDO('sqlite::memory:'); // no tables: broken cache
$broken = daily_digest_build($pdo, $today);
check('a broken recap never stops the email', [$broken['profit_note'], $broken['people']['Jake Bradshaw']['profit'], count($broken['people']['Jake Bradshaw']['past_due'])], ['the Billing Recap could not be read', [], 2]);
$GLOBALS['daily_digest_recap_pdo'] = $recap;

// Escaping
$pdo->exec("UPDATE general_todos SET description = '<script>x</script> & co' WHERE description = 'Call back about printer'");
$html = daily_digest_email_for(daily_digest_build($pdo, $today), 'Claire Hayden')['html'];
check('to-do text is escaped', [str_contains($html, '<script>x'), str_contains($html, '&lt;script&gt;x&lt;/script&gt; &amp; co')], [false, true]);

// Sending (shared by the cron and the Send Briefing button)
class FakeMailer
{
    public array $sent = [];
    public ?string $failFor = null;
    public function send(string $to, string $subject, string $body, ?string $bcc = null, ?string $from = null, bool $isHtml = false): void
    {
        if ($this->failFor !== null && strcasecmp($to, $this->failFor) === 0) {
            throw new RuntimeException('Graph said no');
        }
        $this->sent[] = [$to, $subject, $isHtml];
    }
}
$data = daily_digest_build($pdo, $today);
$mailer = new FakeMailer();
$mailer->failFor = 'Wdrew@codebluetechnology.com';
$r = daily_digest_send_all($pdo, $data, $mailer, 'Solutions Hub');
check('first send: everyone but the failure', [$r['sent'], $r['skipped'], $r['failed']], [6, 0, 1]);
check('HTML emails to the roster addresses', [count($mailer->sent), $mailer->sent[0][2]], [6, true]);
check('Michael got the team version', in_array(['Mbergamo@codebluetechnology.com', $team['subject'], true], $mailer->sent, true), true);
$mailer->failFor = null;
$r = daily_digest_send_all($pdo, $data, $mailer, 'Solutions Hub');
check('second send only retries the failure', [$r['sent'], $r['skipped'], $r['failed'], end($mailer->sent)[0]], [1, 6, 0, 'Wdrew@codebluetechnology.com']);
$r = daily_digest_send_all($pdo, $data, $mailer, 'Solutions Hub', ['force' => true]);
check('resend reaches everyone again', [$r['sent'], $r['skipped']], [7, 0]);
$before = count($mailer->sent);
$r = daily_digest_send_all($pdo, $data, null, 'x', ['dry_run' => true]);
check('dry run sends nothing', [count($mailer->sent) - $before, $r['results'][0]['status']], [0, 'dry_run']);
$r = daily_digest_send_all($pdo, $data, $mailer, 'x', ['to' => 'me@x.com', 'only' => ['jbradshaw@codebluetechnology.com']]);
check('--to + --only: one email, redirected', [$r['sent'], end($mailer->sent)[0]], [1, 'me@x.com']);
check('log has one row per recipient', (int) $pdo->query("SELECT COUNT(*) FROM daily_digest_log WHERE digest_date = '$today' AND status = 'sent'")->fetchColumn(), 7);

file_put_contents(sys_get_temp_dir() . '/daily-digest-rep.html', $rep['html']);
file_put_contents(sys_get_temp_dir() . '/daily-digest-team.html', $team['html']);

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);

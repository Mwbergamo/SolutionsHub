<?php
/**
 * myday/api/daily-digest-cron.php
 *
 * Sends the Daily Digest email (daily-digest-core.php) to every rep, and the
 * team version to Michael. Run as a cPanel cron job (Advanced -> Cron Jobs)
 * every weekday morning, AFTER the nightly ConnectWise and Sherweb syncs so
 * the numbers are fresh. The server clock may not be Eastern; pick the hour
 * that lands at 7:00 AM Eastern, e.g. on a UTC server:
 *
 *   0 12 * * 1-5 php /home/USERNAME/public_html/myday/api/daily-digest-cron.php
 *
 * (12:00 UTC = 7:00 AM EST; move it to 11 during daylight saving time, or
 * use the server's own time zone if cPanel shows it as Eastern.)
 *
 * Weekends are skipped by the script itself too, so a daily cron line is
 * harmless. Each recipient gets at most one email per day: daily_digest_log
 * records every send, and a re-run only retries the ones that failed.
 *
 * Options
 *   --dry-run          build every email and print who would get what; send nothing
 *   --only=EMAIL       just this one recipient (repeatable)
 *   --to=EMAIL         send everything to this address instead (testing); not logged
 *   --force            send even if already sent today, or on a weekend
 *   --date=YYYY-MM-DD  pretend today is this date (testing)
 *
 * Sends from mail/mail-config.php's default sender (Solutions@codebluetechnology.com),
 * the same mailbox and GraphMailer the "We have a next step!" to-do email uses.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/daily-digest-core.php';

set_time_limit(0);

$opts = getopt('', ['dry-run', 'only:', 'to:', 'force', 'date:']);
$dryRun = isset($opts['dry-run']);
$force = isset($opts['force']);
$only = array_map('strtolower', (array) ($opts['only'] ?? []));
$redirectTo = isset($opts['to']) ? trim((string) $opts['to']) : null;
if (isset($opts['date'])) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $opts['date'])) {
        fwrite(STDERR, "--date must be YYYY-MM-DD\n");
        exit(2);
    }
    $GLOBALS['daily_digest_today'] = (string) $opts['date'];
    $GLOBALS['relationships_sherweb_today'] = (string) $opts['date'];
}
$today = daily_digest_today();

$dow = (int) (new DateTimeImmutable($today))->format('N');
if ($dow >= 6 && !$force) {
    echo "[" . date('c') . "] $today is a weekend; no digest sent (use --force to send anyway).\n";
    exit(0);
}

$pdo = relationships_db();
echo "[" . date('c') . "] Building the Daily Digest for $today...\n";
$data = daily_digest_build($pdo, $today);

$mailer = null;
$fromName = 'Clyde';
if (!$dryRun) {
    $configPath = __DIR__ . '/../../mail/mail-config.php';
    if (!is_file($configPath)) {
        fwrite(STDERR, "Mail is not configured on this server (mail/mail-config.php is missing).\n");
        exit(1);
    }
    $config = require $configPath;
    require_once __DIR__ . '/../../mail/graph-mailer.php';
    $mailer = new GraphMailer(
        tenantId: (string) $config['tenant_id'],
        clientId: (string) $config['client_id'],
        clientSecret: (string) $config['client_secret'],
        senderUserId: (string) $config['sender'],
    );
    $fromName = (string) ($config['from_name'] ?? 'Solutions Hub');
}

$already = $pdo->prepare("SELECT 1 FROM daily_digest_log WHERE digest_date = :d AND lower(recipient_email) = :e AND status = 'sent'");
$log = $pdo->prepare(
    'INSERT INTO daily_digest_log (digest_date, recipient_email, recipient_name, kind, status, error, subject, sent_at)
     VALUES (:d, :e, :n, :k, :s, :err, :subj, datetime(\'now\'))
     ON CONFLICT(digest_date, recipient_email) DO UPDATE SET
       recipient_name = excluded.recipient_name, kind = excluded.kind, status = excluded.status,
       error = excluded.error, subject = excluded.subject, sent_at = excluded.sent_at'
);

$sent = 0;
$skipped = 0;
$failed = 0;
foreach ($data['recipients'] as $name => $r) {
    $email = strtolower($r['email']);
    if ($only !== [] && !in_array($email, $only, true)) {
        continue;
    }
    $kind = $r['oversight'] ? 'oversight' : 'rep';
    if (!$force && $redirectTo === null && !$dryRun) {
        $already->execute([':d' => $today, ':e' => $email]);
        if ($already->fetchColumn()) {
            echo "  skip  $name <$email> (already sent today)\n";
            $skipped++;
            continue;
        }
    }
    try {
        $mail = daily_digest_email_for($data, $name);
        $subject = str_replace(["\r", "\n"], ' ', $mail['subject']);
        if ($dryRun) {
            echo "  would send [$kind] to $name <$email>: $subject\n";
            continue;
        }
        $mailer->send($redirectTo ?? $r['email'], $subject, $mail['html'], null, $fromName, true);
        if ($redirectTo === null) {
            $log->execute([':d' => $today, ':e' => $email, ':n' => $name, ':k' => $kind, ':s' => 'sent', ':err' => null, ':subj' => $subject]);
        }
        echo "  sent  [$kind] $name <" . ($redirectTo ?? $email) . ">: $subject\n";
        $sent++;
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "  FAIL  $name <$email>: " . $e->getMessage() . "\n");
        if ($redirectTo === null && !$dryRun) {
            $log->execute([':d' => $today, ':e' => $email, ':n' => $name, ':k' => $kind, ':s' => 'failed', ':err' => mb_substr($e->getMessage(), 0, 1000), ':subj' => null]);
        }
    }
}

echo "[" . date('c') . "] Done. $sent sent, $skipped already sent, $failed failed.\n";
exit($failed > 0 ? 1 : 0);

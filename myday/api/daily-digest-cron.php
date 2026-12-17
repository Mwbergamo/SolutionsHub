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
    try {
        [$mailer, $fromName] = daily_digest_mailer();
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}

$res = daily_digest_send_all($pdo, $data, $mailer, $fromName, [
    'dry_run' => $dryRun,
    'force' => $force,
    'only' => $only,
    'to' => $redirectTo,
    'on_line' => static function (string $status, string $name, string $email, string $kind, string $detail): void {
        $line = match ($status) {
            'sent' => "  sent  [$kind] $name <$email>: $detail",
            'skipped' => "  skip  $name <$email> (already sent today)",
            'dry_run' => "  would send [$kind] to $name <$email>: $detail",
            default => "  FAIL  $name <$email>: $detail",
        };
        if ($status === 'failed') {
            fwrite(STDERR, $line . "\n");
        } else {
            echo $line . "\n";
        }
    },
]);
$failed = $res['failed'];
echo "[" . date('c') . "] Done. {$res['sent']} sent, {$res['skipped']} already sent, $failed failed.\n";
exit($failed > 0 ? 1 : 0);

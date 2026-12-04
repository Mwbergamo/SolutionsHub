<?php
/**
 * relationships/api/sherweb-cron.php
 *
 * CLI entry point for the nightly Sherweb (Cumulus) renewal sync, run as a
 * cPanel cron job (Advanced -> Cron Jobs), e.g. once a day at 5:15 AM:
 *
 *   15 5 * * * php /home/USERNAME/public_html/relationships/api/sherweb-cron.php
 *
 * Not web-accessible (PHP_SAPI guard). Admins can run the same sync on
 * demand from the renewal board's "Sync now" button. A full run is one
 * request per Sherweb customer plus two, paced ~0.7s apart for Sherweb's
 * 100-requests-per-minute limit -- a couple of minutes for a few hundred
 * customers.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/sherweb-core.php';

set_time_limit(0);
$pdo = relationships_db();

echo '[' . date('c') . "] Starting Sherweb renewal sync...\n";
try {
    $start = relationships_sherweb_sync_start($pdo);
} catch (RelationshipsSherwebError $e) {
    fwrite(STDERR, 'Failed to start Sherweb sync: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "{$start['customers']} Sherweb customers, {$start['total']} queued for subscriptions.\n";

$errors = [];
do {
    $r = relationships_sherweb_sync_step($pdo, 25);
    echo "  processed {$r['processed']} (remaining {$r['remaining']})\n";
    $errors = array_merge($errors, $r['errors']);
    if ($r['fatal'] !== null) {
        fwrite(STDERR, 'Stopped: ' . $r['fatal'] . "\n");
        exit(1);
    }
} while (!$r['done']);

echo '[' . date('c') . '] Done. ' . count($errors) . " customer(s) failed.\n";
foreach ($errors as $e) {
    echo "  - {$e['customer']}: {$e['error']}\n";
}

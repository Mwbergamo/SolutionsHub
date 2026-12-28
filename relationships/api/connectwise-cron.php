<?php
/**
 * relationships/api/connectwise-cron.php
 *
 * CLI entry point for an automated (e.g. nightly) ConnectWise sync, meant
 * to be run as a cPanel cron job:
 *
 *   php /home/USERNAME/public_html/relationships/api/connectwise-cron.php
 *
 * (Bluehost cPanel: Advanced -> Cron Jobs. Once a day is plenty -- this
 * dashboard doesn't need real-time freshness.) Not web-accessible -- see
 * the PHP_SAPI guard below -- so hitting its URL in a browser does
 * nothing. The dashboard's "Sync Now" button (sync.php) runs the exact
 * same underlying sync on demand instead, for testing or an immediate
 * refresh without waiting on cron.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script is CLI-only.');
}

require_once __DIR__ . '/connectwise-sync-core.php';
require_once __DIR__ . '/connectwise-billing-sync-core.php';
require_once __DIR__ . '/connectwise-prospect-sync-core.php';
require_once __DIR__ . '/connectwise-ticket-history-sync-core.php';
require_once __DIR__ . '/connectwise-contacts-sync-core.php';
require_once __DIR__ . '/connectwise-opportunity-sync-core.php';
require_once __DIR__ . '/connectwise-territory-sync-core.php';
require_once __DIR__ . '/connectwise-ytd-billing-sync-core.php';

set_time_limit(0);

$pdo = relationships_db();

echo "[" . date('c') . "] Starting ConnectWise agreement sync...\n";

try {
    $start = relationships_cw_sync_start($pdo);
} catch (RelationshipsConnectWiseError $e) {
    fwrite(STDERR, "Failed to start sync: " . $e->getMessage() . "\n");
    exit(1);
}
echo "Queued {$start['total']} agreements.\n";

$totalErrors = [];
do {
    $result = relationships_cw_sync_step($pdo, 100);
    echo "  processed {$result['processed_this_batch']} (remaining {$result['remaining']}, errors so far {$result['totals']['error']})\n";
    foreach ($result['errors'] as $err) {
        $totalErrors[] = $err;
    }
} while (!$result['done']);

echo "[" . date('c') . "] Done. " . $result['totals']['done'] . " agreements synced, " . $result['totals']['error'] . " failed.\n";

if ($totalErrors !== []) {
    echo "Errors:\n";
    foreach ($totalErrors as $err) {
        echo "  - agreement {$err['agreement_id']} ({$err['company_name']}): {$err['error']}\n";
    }
}

$agreementSyncErrorCount = $result['totals']['error'];

// Monthly Billing (customer_monthly_billing) -- added 2026-09-10, runs
// after the agreement sync above so it only sees customers the agreement
// sync just created/updated. Same "one exit code for the whole run" idea
// -- a billing failure is reported and rolled into the final exit code,
// but never aborts or is aborted by the agreement sync above; the two are
// independent queues.
echo "\n[" . date('c') . "] Starting ConnectWise Monthly Billing sync...\n";

try {
    $billingStart = relationships_cw_billing_sync_start($pdo);
} catch (RelationshipsConnectWiseError $e) {
    fwrite(STDERR, "Failed to start billing sync: " . $e->getMessage() . "\n");
    exit(1);
}
echo "Queued {$billingStart['total']} customers.\n";

$totalBillingErrors = [];
do {
    $billingResult = relationships_cw_billing_sync_step($pdo, 50);
    echo "  processed {$billingResult['processed_this_batch']} (remaining {$billingResult['remaining']}, errors so far {$billingResult['totals']['error']})\n";
    foreach ($billingResult['errors'] as $err) {
        $totalBillingErrors[] = $err;
    }
} while (!$billingResult['done']);

echo "[" . date('c') . "] Done. " . $billingResult['totals']['done'] . " customers' billing synced, " . $billingResult['totals']['error'] . " failed.\n";

if ($totalBillingErrors !== []) {
    echo "Billing errors:\n";
    foreach ($totalBillingErrors as $err) {
        echo "  - customer {$err['customer_id']} ({$err['company_name']}): {$err['error']}\n";
    }
}

// Prospect companies (customers.is_prospect_only) -- added 2026-09-10, runs
// last so it only sees companies the agreement sync above did NOT just
// turn into a real customer this run. Same "one exit code for the whole
// run" idea as billing above -- independent queue, a failure here doesn't
// retroactively un-succeed the two syncs that already completed.
echo "\n[" . date('c') . "] Starting ConnectWise Prospect Companies sync...\n";

try {
    $prospectStart = relationships_cw_prospect_sync_start($pdo);
} catch (RelationshipsConnectWiseError $e) {
    fwrite(STDERR, "Failed to start prospect sync: " . $e->getMessage() . "\n");
    exit(1);
}
echo "Queued {$prospectStart['total']} companies.\n";

$totalProspectErrors = [];
do {
    $prospectResult = relationships_cw_prospect_sync_step($pdo, 100);
    echo "  processed {$prospectResult['processed_this_batch']} (remaining {$prospectResult['remaining']}, errors so far {$prospectResult['totals']['error']})\n";
    foreach ($prospectResult['errors'] as $err) {
        $totalProspectErrors[] = $err;
    }
} while (!$prospectResult['done']);

echo "[" . date('c') . "] Done. " . $prospectResult['totals']['done'] . " companies synced, " . $prospectResult['totals']['error'] . " failed.\n";

if ($totalProspectErrors !== []) {
    echo "Prospect errors:\n";
    foreach ($totalProspectErrors as $err) {
        echo "  - company {$err['connectwise_id']} ({$err['company_name']}): {$err['error']}\n";
    }
}

// Ticket History (customer_ticket_count_history / customers.ticket_count_ytd)
// -- added 2026-09-10, runs after Prospects so the front-page dashboard's
// Service Tickets YTD + trend cover every real customer this run (including
// any the agreement sync above just created). Same independent-queue,
// roll-into-the-final-exit-code pattern as billing/prospects.
echo "\n[" . date('c') . "] Starting ConnectWise Ticket History sync...\n";

try {
    $ticketHistoryStart = relationships_cw_ticket_history_sync_start($pdo);
} catch (RelationshipsConnectWiseError $e) {
    fwrite(STDERR, "Failed to start ticket history sync: " . $e->getMessage() . "\n");
    exit(1);
}
echo "Queued {$ticketHistoryStart['total']} customers.\n";

$totalTicketHistoryErrors = [];
do {
    $ticketHistoryResult = relationships_cw_ticket_history_sync_step($pdo, 50);
    echo "  processed {$ticketHistoryResult['processed_this_batch']} (remaining {$ticketHistoryResult['remaining']}, errors so far {$ticketHistoryResult['totals']['error']})\n";
    foreach ($ticketHistoryResult['errors'] as $err) {
        $totalTicketHistoryErrors[] = $err;
    }
} while (!$ticketHistoryResult['done']);

echo "[" . date('c') . "] Done. " . $ticketHistoryResult['totals']['done'] . " customers' ticket history synced, " . $ticketHistoryResult['totals']['error'] . " failed.\n";

if ($totalTicketHistoryErrors !== []) {
    echo "Ticket history errors:\n";
    foreach ($totalTicketHistoryErrors as $err) {
        echo "  - customer {$err['customer_id']} ({$err['company_name']}): {$err['error']}\n";
    }
}

// Contacts (contacts / customer_contact_count_history / customers.active_contact_count)
// -- added 2026-09-10, runs last. Same independent-queue pattern.
echo "\n[" . date('c') . "] Starting ConnectWise Contacts sync...\n";

try {
    $contactsStart = relationships_cw_contacts_sync_start($pdo);
} catch (RelationshipsConnectWiseError $e) {
    fwrite(STDERR, "Failed to start contacts sync: " . $e->getMessage() . "\n");
    exit(1);
}
echo "Queued {$contactsStart['total']} customers.\n";

$totalContactsErrors = [];
do {
    $contactsResult = relationships_cw_contacts_sync_step($pdo, 50);
    echo "  processed {$contactsResult['processed_this_batch']} (remaining {$contactsResult['remaining']}, errors so far {$contactsResult['totals']['error']})\n";
    foreach ($contactsResult['errors'] as $err) {
        $totalContactsErrors[] = $err;
    }
} while (!$contactsResult['done']);

echo "[" . date('c') . "] Done. " . $contactsResult['totals']['done'] . " customers' contacts synced, " . $contactsResult['totals']['error'] . " failed.\n";

if ($totalContactsErrors !== []) {
    echo "Contacts errors:\n";
    foreach ($totalContactsErrors as $err) {
        echo "  - customer {$err['customer_id']} ({$err['company_name']}): {$err['error']}\n";
    }
}

// Opportunity/Risk ranking's Customer-Experience ticket signal (added
// 2026-10-05 per Michael's "routine recommendation agent" request) --
// runs last, same independent-queue pattern. Deliberately does NOT depend
// on the Territory sync (which runs later in this script, since 2026-12-11)
// since it only needs each
// customer's connectwise_id, not its territory_name.
echo "\n[" . date('c') . "] Starting ConnectWise Opportunity (ticket dispatch) sync...\n";

try {
    $opportunityStart = relationships_cw_opportunity_sync_start($pdo);
} catch (RelationshipsConnectWiseError $e) {
    fwrite(STDERR, "Failed to start opportunity sync: " . $e->getMessage() . "\n");
    exit(1);
}
echo "Queued {$opportunityStart['total']} customers.\n";

$totalOpportunityErrors = [];
do {
    $opportunityResult = relationships_cw_opportunity_sync_step($pdo, 20);
    echo "  processed {$opportunityResult['processed_this_batch']} (remaining {$opportunityResult['remaining']}, errors so far {$opportunityResult['totals']['error']})\n";
    foreach ($opportunityResult['errors'] as $err) {
        $totalOpportunityErrors[] = $err;
    }
} while (!$opportunityResult['done']);

echo "[" . date('c') . "] Done. " . $opportunityResult['totals']['done'] . " customers' ticket dispatch counts synced, " . $opportunityResult['totals']['error'] . " failed.\n";

if ($totalOpportunityErrors !== []) {
    echo "Opportunity sync errors:\n";
    foreach ($totalOpportunityErrors as $err) {
        echo "  - customer {$err['customer_id']} ({$err['company_name']}): {$err['error']}\n";
    }
}

// "Dollars Billed YTD" (customer_ytd_billing) -- added 2026-10-22 for
// Michael's "Top 50" clients feature. Not a queue/start()/step() pair
// like every sync above -- a single /finance/invoices call covers every
// customer at once (see connectwise-ytd-billing-sync-core.php's file
// header), so there's nothing to loop. Runs last for the same reason
// Contacts/Opportunity do: it only needs connectwise_id, so it doesn't
// care whether it runs before or after the other syncs, and a failure
// here shouldn't block anything that already succeeded.
echo "\n[" . date('c') . "] Starting ConnectWise Dollars Billed YTD sync...\n";

$ytdBillingError = null;
try {
    $ytdBillingResult = relationships_cw_ytd_billing_sync($pdo);
    echo "Done. {$ytdBillingResult['invoices_counted']} invoice(s) counted toward {$ytdBillingResult['companies_billed']} compan" .
        ($ytdBillingResult['companies_billed'] === 1 ? 'y' : 'ies') .
        ", {$ytdBillingResult['customers_matched']} matched to tracked customers (year {$ytdBillingResult['year']}, {$ytdBillingResult['invoices_seen']} invoice(s) seen total).\n";
} catch (Throwable $e) {
    $ytdBillingError = $e->getMessage();
    fwrite(STDERR, "Dollars Billed YTD sync failed: {$ytdBillingError}\n");
}

// Territory + Client Coordinator (added to the nightly run 2026-12-11): the territory sync used to run only
// from the dashboard's button; it now also reads each customer's Client Coordinator from the ConnectWise
// Team tab (connectwise-territory-sync-core.php), which should stay current without anyone clicking.
// A failure here is reported and the run continues.
echo "\n[" . date('c') . "] Starting ConnectWise Territory + Client Coordinator sync...\n";
$territoryError = null;
try {
    $territoryStart = relationships_cw_territory_sync_start($pdo);
    echo "Queued {$territoryStart['total']} companies.\n";
    $territoryErrors = [];
    do {
        $territoryResult = relationships_cw_territory_sync_step($pdo, 50);
        echo "  processed {$territoryResult['processed_this_batch']} (remaining {$territoryResult['remaining']}, errors so far {$territoryResult['totals']['error']})\n";
        foreach ($territoryResult['errors'] as $err) {
            $territoryErrors[] = $err;
        }
    } while (!$territoryResult['done']);
    echo "[" . date('c') . "] Done. " . $territoryResult['totals']['done'] . " companies processed, " . $territoryResult['totals']['error'] . " failed.\n";
    foreach ($territoryErrors as $err) {
        echo "  - company {$err['connectwise_id']} ({$err['company_name']}): {$err['error']}\n";
    }
} catch (Throwable $e) {
    $territoryError = $e->getMessage();
    fwrite(STDERR, "Territory + Client Coordinator sync failed: {$territoryError}\n");
}

// Billing Recap (added 2026-12-28): ConnectWise's Company Finance > Recap for every customer
// (finance-recap-core.php). The first run pulls about two years; after that, recent months nightly and
// older ones weekly. A failed month keeps its last good numbers and is retried the next night.
echo "\n[" . date('c') . "] Starting Billing Recap sync...\n";
$recapError = null;
try {
    require_once __DIR__ . '/finance-recap-core.php';
    $recapPdo = finance_recap_db();
    echo 'Queued ' . finance_recap_sync_start($recapPdo) . " month job(s).\n";
    do {
        $recapResult = finance_recap_sync_step($recapPdo);
        if ($recapResult['error'] !== null) {
            $recapError = $recapResult['error'];
            fwrite(STDERR, "  - {$recapResult['job']['month']} {$recapResult['job']['part']}: {$recapResult['error']}\n");
        }
    } while (!$recapResult['done']);
    echo "[" . date('c') . "] Done. {$recapResult['failed']} of {$recapResult['total']} month job(s) failed.\n";
} catch (Throwable $e) {
    $recapError = $e->getMessage();
    fwrite(STDERR, "Billing Recap sync failed: {$recapError}\n");
}

// To-do assignees (added 2026-12-07): every active CodeBlue ConnectWise member, for the Outlook
// add-in's "Assigned to" list (cw-members-core.php). A failure keeps yesterday's list.
echo "\n[" . date('c') . "] Refreshing ConnectWise members (to-do assignees)...\n";
$membersError = null;
try {
    require_once __DIR__ . '/cw-members-core.php';
    echo 'Done. ' . relationships_cw_members_sync($pdo) . " active CodeBlue member(s).\n";
} catch (Throwable $e) {
    $membersError = $e->getMessage();
    fwrite(STDERR, "ConnectWise members refresh failed: {$membersError}\n");
}

exit((
    $agreementSyncErrorCount > 0
    || $billingResult['totals']['error'] > 0
    || $prospectResult['totals']['error'] > 0
    || $ticketHistoryResult['totals']['error'] > 0
    || $contactsResult['totals']['error'] > 0
    || $opportunityResult['totals']['error'] > 0
    || $ytdBillingError !== null
    || $membersError !== null
    || $recapError !== null
) ? 1 : 0);

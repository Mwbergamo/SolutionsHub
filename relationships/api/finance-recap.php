<?php
/**
 * relationships/api/finance-recap.php
 *
 * The Billing Recap card on a customer (finance-recap-core.php). Shows employee cost and margin, so a
 * sign-in isn't enough: CRCs, account managers and the Client Finance group can read it
 * (relationships_can_view_finance_recap()). Syncing and diagnose are the Client Finance group's only --
 * a sync covers every customer, and diagnose shows an individual's hourly cost.
 *
 * GET  ?action=get&customer_id=N      -> { ok, available, recap, members (PeopleFirst member pricing, null otherwise), sync }
 * GET  ?action=status                 -> { ok, sync }
 * GET  ?action=diagnose&customer_id=N -> every candidate total per period + one raw time entry, for matching the live Recap
 * GET  ?action=rows&customer_id=N[&month=YYYY-MM] -> every stored time entry on an agreement, and that month's raw from ConnectWise
 * POST ?action=start { all?: bool }   -> queues what's due: { ok, queued }
 * POST ?action=step                   -> runs one job; call until done: { ok, done, pending, failed, total, ... }
 */
declare(strict_types=1);

require_once __DIR__ . '/_util.php';
require_once __DIR__ . '/territory-access.php';
require_once __DIR__ . '/../../auth/client-finance-access.php';
require_once __DIR__ . '/finance-recap-core.php';

$rel = relationships_db();
$user = relationships_require_login($rel);
$allowedTerritories = relationships_allowed_territories($rel);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close(); // a sync step takes a while; don't block this person's other requests
}
$action = (string) ($_GET['action'] ?? '');
if (!relationships_can_view_finance_recap($rel, $user)) {
    relationships_respond(403, ['ok' => false, 'error' => 'You do not have access to the Billing Recap.']);
}
if ($action !== 'get' && !client_finance_email_allowed((string) ($user['email'] ?? ''))) {
    relationships_respond(403, ['ok' => false, 'error' => 'Only the Client Finance group can sync the Billing Recap.']);
}
$pdo = finance_recap_db();

/** The ConnectWise company id for ?customer_id=, or null for a customer that isn't linked. */
function finance_recap_requested_company(PDO $rel, ?array $allowedTerritories): ?int
{
    $q = $rel->prepare('SELECT connectwise_id, territory_name FROM customers WHERE id = :id');
    $q->execute([':id' => (int) ($_GET['customer_id'] ?? 0)]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if ($c === false) {
        relationships_respond(404, ['ok' => false, 'error' => 'Customer not found.']);
    }
    relationships_require_territory_scope($allowedTerritories, $c['territory_name']);
    $cw = trim((string) $c['connectwise_id']);
    return ctype_digit($cw) ? (int) $cw : null;
}

try {
    if ($action === 'get') {
        $cw = finance_recap_requested_company($rel, $allowedTerritories);
        relationships_respond(200, ['ok' => true, 'available' => $cw !== null, 'recap' => $cw === null ? null : finance_recap_build($pdo, $cw),
            'members' => $cw === null ? null : finance_recap_member_pricing($pdo, $rel, (int) $_GET['customer_id']), 'sync' => finance_recap_sync_status($pdo)]);
    }
    if ($action === 'status') {
        relationships_respond(200, ['ok' => true, 'sync' => finance_recap_sync_status($pdo)]);
    }
    if ($action === 'diagnose') {
        $cw = finance_recap_requested_company($rel, $allowedTerritories);
        if ($cw === null) {
            relationships_respond(400, ['ok' => false, 'error' => 'This customer is not linked to ConnectWise.']);
        }
        try {
            $sample = relationships_cw_request('/time/entries', ['conditions' => "company/id=$cw and agreement/id!=null", 'orderBy' => 'id desc', 'pageSize' => '1'])[0] ?? null;
            unset($sample['notes'], $sample['internalNotes']);
        } catch (Throwable $e) {
            $sample = ['error' => $e->getMessage()];
        }
        relationships_respond(200, ['ok' => true, 'recap' => finance_recap_build($pdo, $cw), 'candidates' => finance_recap_diagnose($pdo, $cw), 'raw_time_entry' => $sample, 'sync' => finance_recap_sync_status($pdo)]);
    }
    if ($action === 'rows') {
        $cw = finance_recap_requested_company($rel, $allowedTerritories);
        $q = $pdo->prepare('SELECT id, month, status, billable_option, actual_hours, wip_hours, invoice_hours, agreement_hours, hourly_cost, work_type, invoice_id FROM time_entries WHERE cw_company_id = :c AND agreement_id IS NOT NULL ORDER BY id');
        $q->execute([':c' => $cw ?? 0]);
        $raw = [];
        $month = (string) ($_GET['month'] ?? '');
        if ($cw !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            [$from, $to] = finance_recap_month_bounds($month, true);
            foreach (relationships_cw_list('/time/entries', "company/id=$cw and timeStart>=[$from] and timeStart<[$to]", [
                'id', 'status', 'billableOption', 'actualHours', 'hoursBilled', 'invoiceHours', 'hoursDeduct', 'hourlyRate', 'hourlyCost', 'overageRate',
                'agreementHours', 'agreementAmount', 'agreementAdjustment', 'adjustment', 'extendedInvoiceAmount', 'invoiceReady', 'agreement', 'invoice', 'workType', 'workRole',
            ], 1000) as $t) {
                unset($t['_info']);
                $raw[] = $t;
            }
        }
        relationships_respond(200, ['ok' => true, 'time' => $q->fetchAll(PDO::FETCH_ASSOC), 'raw' => $raw]);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        relationships_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
    }
    if ($action === 'start') {
        relationships_respond(200, ['ok' => true, 'queued' => finance_recap_sync_start($pdo, !empty(relationships_read_json_body()['all']))]);
    }
    if ($action === 'step') {
        set_time_limit(300);
        relationships_respond(200, ['ok' => true] + finance_recap_sync_step($pdo));
    }
} catch (Throwable $e) {
    relationships_respond(500, ['ok' => false, 'error' => $e->getMessage()]);
}
relationships_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

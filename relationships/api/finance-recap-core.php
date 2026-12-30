<?php
/**
 * relationships/api/finance-recap-core.php
 *
 * ConnectWise's Company Finance > Recap, per customer, inside Relationships -- added 2026-12-28 per
 * Michael: "It keeps track of Billed Hours, Non-Billed Agreement Hours and Written-off hours ... there
 * is no warning currently for sinking profitability ... I need the same data within Relationship Manager."
 *
 * ConnectWise's API has no Recap endpoint that we know of, so this copies the records the Recap adds up
 * and does the same arithmetic. Records (not totals) are kept so a row can be corrected without
 * another sync, and so alerts can later name the ticket or engineer behind a number.
 *
 * Own database (data/finance-recap.sqlite): tens of thousands of time entries, rewritten nightly,
 * shouldn't hold locks on relationships.sqlite. It is only a cache -- safe to delete and re-sync.
 *
 * Sync: one job per (month, part). Every call covers ALL companies, so a full pull is a few hundred
 * ConnectWise calls. The current and previous two months refresh nightly; older months weekly,
 * because time can still be approved, invoiced or moved to an agreement long after it was entered.
 *
 * ===== HOW EACH ROW IS CALCULATED =====
 * Confirmed from Michael's Koalafi screenshots (2026-12-28), all four columns:
 *   - Total Hours = billed + non-billed agreement + WIP + unapproved + non-billable + written-off,
 *     so every time entry counts in exactly one row.
 *   - Revenue = invoices + credit memos, before sales tax. Total Cost = employee + expense + product. GP = the difference.
 * Confirmed by comparing our first live sync with Koalafi's Recap (2026-12-28):
 *   - Every hours row, Billed included, goes by the date the work was done, not the invoice date.
 *   - Employee Cost, exact in all four columns.
 *   - Billed Products and Product Cost: quantity x the unit price/cost ROUNDED TO THE CENT, without Do Not
 *     Bill lines. Not extCost: it can be $0 on a line with a real unit cost (a $1,056 one in April 2026).
 *   - Expense Cost: mileage entries carry miles in `amount`; their dollars are in `billAmount`.
 *   - Agreements section: lines on agreement invoices only (Do Not Bill lines cost, but earn nothing),
 *     unit price/cost not rounded; time by the share its agreement covers, each entry rounded to the cent;
 *     expenses only for the part the agreement covers, not ones invoiced to the customer.
 * With these, every Billing row matches Koalafi to the cent and Agreement Cost is within $0.28 on $411,640.
 * Seen once, so watch it on other customers: finance_recap_is_one_off().
 * How the matching rows were worked out:
 *   - Non-billable wins over status: ConnectWise writes Do Not Bill time off automatically, yet Koalafi
 *     shows 268.99 non-billable hours and 0 written off.
 *   - Employee Cost covers every hour entered, whatever its status: cost / Total Hours is a steady
 *     $66-77 in all four columns; leaving WIP and unapproved out would make December $103+.
 */

declare(strict_types=1);

require_once __DIR__ . '/connectwise.php';

const FINANCE_RECAP_LEAD_MONTHS = 3;   // time/expenses this long before last January can sit on its invoices
const FINANCE_RECAP_RECENT_MONTHS = 3; // refreshed nightly; older months weekly
const FINANCE_RECAP_SCHEMA = 3;         // bump when a table changes: the cache is dropped and re-synced
const FINANCE_RECAP_PARTS = ['time', 'expenses', 'billing'];

function finance_recap_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . __DIR__ . '/../data/finance-recap.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 8000');
        finance_recap_migrate($pdo);
    }
    return $pdo;
}

function finance_recap_migrate(PDO $pdo): void
{
    if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() !== FINANCE_RECAP_SCHEMA) {
        $pdo->exec('BEGIN IMMEDIATE');
        // Checked again inside the lock: another request may have just done this.
        if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() !== FINANCE_RECAP_SCHEMA) {
            foreach (['time_entries', 'invoices', 'products', 'expenses', 'sync_jobs'] as $t) {
                $pdo->exec("DROP TABLE IF EXISTS $t");
            }
            $pdo->exec('PRAGMA user_version = ' . FINANCE_RECAP_SCHEMA);
        }
        $pdo->exec('COMMIT');
    }
    // month = the record's own month ("YYYY-MM"), Eastern. Hour fields are ConnectWise's: actual (as
    // entered), wip (hoursBilled, after rounding), invoice, agreement (covered by the agreement).
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS time_entries (
            id INTEGER PRIMARY KEY,
            month TEXT NOT NULL,
            entry_date TEXT NOT NULL,
            cw_company_id INTEGER NOT NULL,
            status TEXT NOT NULL,
            billable_option TEXT NOT NULL,
            actual_hours REAL NOT NULL DEFAULT 0,
            wip_hours REAL NOT NULL DEFAULT 0,
            invoice_hours REAL NOT NULL DEFAULT 0,
            agreement_hours REAL NOT NULL DEFAULT 0,
            hourly_cost REAL,
            agreement_id INTEGER,
            invoice_id INTEGER,
            member TEXT NOT NULL DEFAULT '',
            work_type TEXT NOT NULL DEFAULT '',
            charge_to_type TEXT NOT NULL DEFAULT '',
            charge_to_id INTEGER
        );
        CREATE INDEX IF NOT EXISTS idx_fr_time_company ON time_entries(cw_company_id);
        CREATE INDEX IF NOT EXISTS idx_fr_time_month ON time_entries(month);
        CREATE INDEX IF NOT EXISTS idx_fr_time_agreement ON time_entries(agreement_id);
        CREATE TABLE IF NOT EXISTS invoices (
            id INTEGER PRIMARY KEY,
            month TEXT NOT NULL,
            invoice_number TEXT NOT NULL DEFAULT '',
            invoice_date TEXT NOT NULL,
            cw_company_id INTEGER NOT NULL,
            type TEXT NOT NULL DEFAULT '',
            apply_to_type TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT '',
            total REAL NOT NULL DEFAULT 0,
            subtotal REAL NOT NULL DEFAULT 0,
            sales_tax REAL NOT NULL DEFAULT 0,
            service_total REAL NOT NULL DEFAULT 0,
            expense_total REAL NOT NULL DEFAULT 0,
            product_total REAL NOT NULL DEFAULT 0,
            agreement_amount REAL NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_fr_inv_company ON invoices(cw_company_id);
        CREATE INDEX IF NOT EXISTS idx_fr_inv_month ON invoices(month);
        CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY,
            invoice_id INTEGER NOT NULL,
            agreement_id INTEGER,
            quantity REAL NOT NULL DEFAULT 0,
            unit_price REAL NOT NULL DEFAULT 0,
            unit_cost REAL NOT NULL DEFAULT 0,
            ext_cost REAL,
            billable_option TEXT NOT NULL DEFAULT '',
            part TEXT -- part number; NULL on rows synced before 2026-12-29
        );
        CREATE INDEX IF NOT EXISTS idx_fr_prod_invoice ON products(invoice_id);
        CREATE TABLE IF NOT EXISTS expenses (
            id INTEGER PRIMARY KEY,
            month TEXT NOT NULL,
            entry_date TEXT NOT NULL,
            cw_company_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT '',
            billable_option TEXT NOT NULL DEFAULT '',
            amount REAL NOT NULL DEFAULT 0, -- dollars, mileage included
            agreement_amount REAL NOT NULL DEFAULT 0, -- the part its agreement covers
            agreement_id INTEGER,
            invoice_id INTEGER
        );
        CREATE INDEX IF NOT EXISTS idx_fr_exp_company ON expenses(cw_company_id);
        CREATE INDEX IF NOT EXISTS idx_fr_exp_month ON expenses(month);
        CREATE TABLE IF NOT EXISTS sync_jobs (
            month TEXT NOT NULL,
            part TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            synced_at TEXT,
            rows_synced INTEGER,
            error TEXT,
            PRIMARY KEY (month, part)
        );
    SQL);
    // Part numbers came later: add the column and re-pull invoices, keeping the old rows until each month lands.
    $hasPart = static fn (): bool => in_array('part', array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true);
    if (!$hasPart()) {
        $pdo->exec('BEGIN IMMEDIATE');
        if (!$hasPart()) {
            $pdo->exec('ALTER TABLE products ADD COLUMN part TEXT');
            $pdo->exec("UPDATE sync_jobs SET status = 'pending' WHERE part = 'billing'");
        }
        $pdo->exec('COMMIT');
    }
}

/* ------------------------------------------------------------------ dates */

function finance_recap_today(): string
{
    return $GLOBALS['finance_recap_today'] ?? (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->format('Y-m-d');
}

/** Every month to keep, oldest first: last January minus the lead-in, through this month. */
function finance_recap_months(string $today): array
{
    $d = (new DateTimeImmutable(((int) substr($today, 0, 4) - 1) . '-01-01'))->modify('-' . FINANCE_RECAP_LEAD_MONTHS . ' months');
    $out = [];
    for ($end = substr($today, 0, 7); $d->format('Y-m') <= $end; $d = $d->modify('+1 month')) {
        $out[] = $d->format('Y-m');
    }
    return $out;
}

/** The Recap's four columns: key => [label, first month, last month]. */
function finance_recap_periods(string $today): array
{
    $y = (int) substr($today, 0, 4);
    $m = substr($today, 5, 2);
    $mon = (new DateTimeImmutable($today))->format('M');
    return [
        'mtd' => ["$mon $y MTD", "$y-$m", "$y-$m"],
        'last_year_month' => ["$mon " . ($y - 1) . ' Total', ($y - 1) . "-$m", ($y - 1) . "-$m"],
        'ytd' => ["$y YTD", "$y-01", "$y-$m"],
        'last_year' => [($y - 1) . ' Total', ($y - 1) . '-01', ($y - 1) . '-12'],
    ];
}

/** [start, end) of an Eastern month as ConnectWise condition values. $utc: real timestamps, not date-only fields. */
function finance_recap_month_bounds(string $month, bool $utc): array
{
    $start = new DateTimeImmutable($month . '-01 00:00:00', new DateTimeZone($utc ? 'America/New_York' : 'UTC'));
    $z = new DateTimeZone('UTC');
    return [$start->setTimezone($z)->format('Y-m-d\TH:i:s\Z'), $start->modify('+1 month')->setTimezone($z)->format('Y-m-d\TH:i:s\Z')];
}

/* ------------------------------------------------------------------ sync */

/**
 * Queues what's due: anything never synced or failed, recent months not refreshed in 12 hours, older
 * months not refreshed in 6 days ($all = everything). Drops months outside the window. Returns jobs waiting.
 */
function finance_recap_sync_start(PDO $pdo, bool $all = false, ?string $today = null): int
{
    $months = finance_recap_months($today ?? finance_recap_today());
    $pdo->beginTransaction();
    $ins = $pdo->prepare("INSERT OR IGNORE INTO sync_jobs (month, part) VALUES (:m, :p)");
    foreach ($months as $m) {
        foreach (FINANCE_RECAP_PARTS as $p) {
            $ins->execute([':m' => $m, ':p' => $p]);
        }
    }
    $recentFrom = $months[max(0, count($months) - FINANCE_RECAP_RECENT_MONTHS)];
    $pdo->prepare(
        "UPDATE sync_jobs SET status = 'pending', error = NULL
          WHERE :all = 1 OR status = 'error' OR synced_at IS NULL
             OR (month >= :recent AND synced_at < datetime('now', '-12 hours'))
             OR (month < :recent AND synced_at < datetime('now', '-6 days'))"
    )->execute([':all' => $all ? 1 : 0, ':recent' => $recentFrom]);
    foreach (['time_entries', 'expenses', 'sync_jobs'] as $t) {
        $pdo->prepare("DELETE FROM $t WHERE month < :m")->execute([':m' => $months[0]]);
    }
    $pdo->prepare('DELETE FROM products WHERE invoice_id IN (SELECT id FROM invoices WHERE month < :m)')->execute([':m' => $months[0]]);
    $pdo->prepare('DELETE FROM invoices WHERE month < :m')->execute([':m' => $months[0]]);
    $pdo->commit();
    return (int) $pdo->query("SELECT COUNT(*) FROM sync_jobs WHERE status = 'pending'")->fetchColumn();
}

/**
 * Runs the next job (newest month first, so current numbers land soonest).
 * $list (tests) stands in for relationships_cw_list(). A failure is recorded and keeps the old rows.
 */
function finance_recap_sync_step(PDO $pdo, ?callable $list = null): array
{
    $list ??= static fn (string $path, string $cond, array $fields): array => relationships_cw_list($path, $cond, $fields, 1000);
    $job = $pdo->query("SELECT month, part FROM sync_jobs WHERE status = 'pending' ORDER BY month DESC, part ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $error = null;
    if ($job !== false) {
        $rows = null;
        try {
            $rows = match ($job['part']) {
                'time' => finance_recap_sync_time($pdo, $job['month'], $list),
                'expenses' => finance_recap_sync_expenses($pdo, $job['month'], $list),
                'billing' => finance_recap_sync_billing($pdo, $job['month'], $list),
            };
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
        $pdo->prepare(
            "UPDATE sync_jobs SET status = :s, error = :e, rows_synced = COALESCE(:n, rows_synced),
                    synced_at = CASE WHEN :s2 = 'done' THEN datetime('now') ELSE synced_at END
              WHERE month = :m AND part = :p"
        )->execute([':s' => $error === null ? 'done' : 'error', ':s2' => $error === null ? 'done' : 'error', ':e' => $error === null ? null : substr($error, 0, 500), ':n' => $rows, ':m' => $job['month'], ':p' => $job['part']]);
    }
    $status = finance_recap_sync_status($pdo);
    return ['job' => $job ?: null, 'error' => $error, 'done' => $status['pending'] === 0] + $status;
}

function finance_recap_sync_status(PDO $pdo): array
{
    $c = $pdo->query('SELECT status, COUNT(*) FROM sync_jobs GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    return [
        'pending' => (int) ($c['pending'] ?? 0),
        'failed' => (int) ($c['error'] ?? 0),
        'total' => array_sum(array_map('intval', $c)),
        'never_synced' => (int) $pdo->query('SELECT COUNT(*) FROM sync_jobs WHERE synced_at IS NULL')->fetchColumn(),
        'last_synced_at' => $pdo->query('SELECT MAX(synced_at) FROM sync_jobs')->fetchColumn() ?: null,
        'last_error' => $pdo->query("SELECT month || ' ' || part || ': ' || error FROM sync_jobs WHERE status = 'error' ORDER BY month DESC LIMIT 1")->fetchColumn() ?: null,
    ];
}

/** ConnectWise's enum-ish strings, comparable: "BilledAgreement" / "Billed Agreement" -> "billedagreement". */
function finance_recap_key($v): string
{
    return strtolower((string) preg_replace('/[^A-Za-z]/', '', (string) $v));
}

/** hourlyCost arrives as text; null when ConnectWise withheld it or left it blank (never a silent $0). */
function finance_recap_cost($v): ?float
{
    $s = preg_replace('/[^0-9.\-]/', '', (string) ($v ?? ''));
    return is_numeric($s) ? (float) $s : null;
}

function finance_recap_ref(array $row, string $key): ?int
{
    $id = (int) ($row[$key]['id'] ?? 0);
    return $id > 0 ? $id : null;
}

function finance_recap_sync_time(PDO $pdo, string $month, callable $list): int
{
    [$from, $to] = finance_recap_month_bounds($month, true);
    $rows = $list('/time/entries', "timeStart>=[$from] and timeStart<[$to]", [
        'id', 'company', 'timeStart', 'status', 'billableOption', 'actualHours', 'hoursBilled', 'invoiceHours', 'agreementHours',
        'hourlyCost', 'agreement', 'invoice', 'member', 'workType', 'chargeToType', 'chargeToId',
    ]);
    $tz = new DateTimeZone('America/New_York');
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM time_entries WHERE month = :m')->execute([':m' => $month]);
    $ins = $pdo->prepare(
        'INSERT OR REPLACE INTO time_entries (id, month, entry_date, cw_company_id, status, billable_option, actual_hours, wip_hours, invoice_hours,
                agreement_hours, hourly_cost, agreement_id, invoice_id, member, work_type, charge_to_type, charge_to_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $n = 0;
    foreach ($rows as $t) {
        $company = finance_recap_ref($t, 'company');
        if ($company === null) {
            continue; // internal time with no company (vacation, meetings) -- on nobody's Recap
        }
        $actual = (float) ($t['actualHours'] ?? 0);
        $wip = isset($t['hoursBilled']) ? (float) $t['hoursBilled'] : $actual;
        $ins->execute([
            (int) $t['id'], $month, (new DateTimeImmutable((string) $t['timeStart']))->setTimezone($tz)->format('Y-m-d'), $company,
            finance_recap_key($t['status'] ?? ''), finance_recap_key($t['billableOption'] ?? ''),
            $actual, $wip, isset($t['invoiceHours']) ? (float) $t['invoiceHours'] : $wip, (float) ($t['agreementHours'] ?? 0),
            finance_recap_cost($t['hourlyCost'] ?? null), finance_recap_ref($t, 'agreement'), finance_recap_ref($t, 'invoice'),
            (string) ($t['member']['name'] ?? ''), (string) ($t['workType']['name'] ?? ''), (string) ($t['chargeToType'] ?? ''),
            isset($t['chargeToId']) ? (int) $t['chargeToId'] : null,
        ]);
        $n++;
    }
    $pdo->commit();
    return $n;
}

function finance_recap_sync_expenses(PDO $pdo, string $month, callable $list): int
{
    [$from, $to] = finance_recap_month_bounds($month, false);
    $rows = $list('/expense/entries', "date>=[$from] and date<[$to]", ['id', 'company', 'date', 'type', 'amount', 'billAmount', 'agreementAmount', 'status', 'billableOption', 'agreement', 'invoice']);
    $mileageTypes = $rows === [] ? [] : array_column(array_filter($list('/expense/types', '', ['id', 'mileageFlag']), static fn (array $t): bool => !empty($t['mileageFlag'])), 'id');
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM expenses WHERE month = :m')->execute([':m' => $month]);
    $ins = $pdo->prepare('INSERT OR REPLACE INTO expenses (id, month, entry_date, cw_company_id, status, billable_option, amount, agreement_id, invoice_id, agreement_amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $n = 0;
    foreach ($rows as $x) {
        $company = finance_recap_ref($x, 'company');
        if ($company === null) {
            continue;
        }
        $ins->execute([(int) $x['id'], $month, substr((string) $x['date'], 0, 10), $company, finance_recap_key($x['status'] ?? ''), finance_recap_key($x['billableOption'] ?? ''), (float) ((in_array($x['type']['id'] ?? null, $mileageTypes, true) ? ($x['billAmount'] ?? 0) : ($x['amount'] ?? 0))), finance_recap_ref($x, 'agreement'), finance_recap_ref($x, 'invoice'), (float) ($x['agreementAmount'] ?? 0)]);
        $n++;
    }
    $pdo->commit();
    return $n;
}

/** The month's invoices and every product line on them. */
function finance_recap_sync_billing(PDO $pdo, string $month, callable $list): int
{
    [$from, $to] = finance_recap_month_bounds($month, false);
    $invoices = $list('/finance/invoices', "date>=[$from] and date<[$to]", [
        'id', 'invoiceNumber', 'date', 'company', 'type', 'applyToType', 'status', 'total', 'subtotal', 'salesTax',
        'serviceTotal', 'expenseTotal', 'productTotal', 'agreementAmount',
    ]);
    $ids = array_values(array_unique(array_map(static fn (array $i): int => (int) $i['id'], $invoices)));
    $products = [];
    foreach (array_chunk($ids, 50) as $chunk) {
        foreach ($list('/procurement/products', 'invoice/id in (' . implode(',', $chunk) . ')', ['id', 'quantity', 'price', 'cost', 'extCost', 'invoice', 'agreement', 'billableOption', 'cancelledFlag', 'catalogItem']) as $p) {
            $products[] = $p;
        }
    }

    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM products WHERE invoice_id IN (SELECT id FROM invoices WHERE month = :m)')->execute([':m' => $month]);
    $pdo->prepare('DELETE FROM invoices WHERE month = :m')->execute([':m' => $month]);
    $insInv = $pdo->prepare(
        'INSERT OR REPLACE INTO invoices (id, month, invoice_number, invoice_date, cw_company_id, type, apply_to_type, status, total, subtotal, sales_tax,
                service_total, expense_total, product_total, agreement_amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($invoices as $i) {
        $total = (float) ($i['total'] ?? 0);
        $tax = (float) ($i['salesTax'] ?? 0);
        $insInv->execute([
            (int) $i['id'], $month, (string) ($i['invoiceNumber'] ?? ''), substr((string) $i['date'], 0, 10), finance_recap_ref($i, 'company') ?? 0,
            finance_recap_key($i['type'] ?? ''), finance_recap_key($i['applyToType'] ?? ''), (string) ($i['status']['name'] ?? ''),
            $total, isset($i['subtotal']) ? (float) $i['subtotal'] : $total - $tax, $tax,
            (float) ($i['serviceTotal'] ?? 0), (float) ($i['expenseTotal'] ?? 0), (float) ($i['productTotal'] ?? 0), (float) ($i['agreementAmount'] ?? 0),
        ]);
    }
    $insProd = $pdo->prepare('INSERT OR REPLACE INTO products (id, invoice_id, agreement_id, quantity, unit_price, unit_cost, billable_option, ext_cost, part) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($products as $p) {
        $invoiceId = finance_recap_ref($p, 'invoice');
        if ($invoiceId === null || !empty($p['cancelledFlag'])) {
            continue;
        }
        $insProd->execute([
            (int) $p['id'], $invoiceId, finance_recap_ref($p, 'agreement'),
            (float) ($p['quantity'] ?? 1), (float) ($p['price'] ?? 0), (float) ($p['cost'] ?? 0),
            finance_recap_key($p['billableOption'] ?? ''), isset($p['extCost']) ? (float) $p['extCost'] : null,
            strtoupper(trim((string) ($p['catalogItem']['identifier'] ?? ''))),
        ]);
    }
    $pdo->commit();
    return count($invoices);
}

/* ------------------------------------------------------------------ the Recap */

/** Which one Recap row a time entry's hours belong to. */
function finance_recap_hours_row(string $status, string $billableOption): string
{
    if (in_array($billableOption, ['donotbill', 'nocharge'], true)) {
        return 'non_billable_hours';
    }
    return match ($status) {
        'billed' => 'billed_hours',
        'billedagreement' => 'agreement_hours',
        'writtenoff' => 'written_off_hours',
        'readytobill', 'approvedbytiertwo' => 'wip_hours',
        default => 'unapproved_hours',
    };
}

/**
 * A one-off charge on an agreement invoice (Koalafi's prorated $1,120 licenses, April 2026) is in Billing but
 * not in Agreements. The only mark ConnectWise leaves on it is an extended cost of $0 beside a real unit cost.
 */
function finance_recap_is_one_off(array $p): bool
{
    return $p['ext_cost'] !== null && abs((float) $p['ext_cost']) < 0.005 && abs((float) $p['quantity'] * (float) $p['unit_cost']) >= 0.005;
}

/** How much of an entry's cost belongs to its agreement (0 to 1): all of it once billed to the agreement, else the covered hours. */
function finance_recap_agreement_share(array $t): float
{
    if ($t['agreement_id'] === null) {
        return 0.0;
    }
    if ($t['status'] === 'billedagreement' || $t['billable_option'] !== 'billable') {
        return 1.0;
    }
    return (float) $t['wip_hours'] > 0 ? min(1.0, (float) $t['agreement_hours'] / (float) $t['wip_hours']) : 0.0;
}

// Corrected agreement profit (Michael, 2026-12-29). The agreements rows keep ConnectWise's numbers; 'actual'
// (the gauges, the loss alerts) differs three ways:
//   - Time on the agreement costs $90 an hour, CodeBlue's standard, not each engineer's ConnectWise rate.
//   - The cost on lines that sell labor is taken out, because the time itself is already counted: the
//     PeopleFirst member line (forecasted minutes per device; SE-FM-USER before July 2026) and CBT-R
//     (staffing hours billed ahead).
//   - Agreement lines paid for by a down payment count as revenue.
const FINANCE_RECAP_LABOR_COST = 90.0;
const FINANCE_RECAP_LABOR_PARTS = ['CBT-PF-MEMBER', 'SE-FM-USER', 'CBT-R'];

/** One customer's amounts for every month in the window: ['YYYY-MM' => [row => amount]]. */
function finance_recap_by_month(PDO $pdo, int $cwCompanyId, string $today): array
{
    $months = finance_recap_months($today);
    $blank = array_fill_keys(['invoices', 'credit_memos', 'billed_hours', 'agreement_hours', 'wip_hours', 'unapproved_hours', 'non_billable_hours', 'written_off_hours',
        'billed_expenses', 'billed_products', 'employee_cost', 'expense_cost', 'product_cost', 'agr_revenue', 'agr_cost', 'agr_line_labor', 'agr_time', 'agr_labor', 'agr_prepaid', 'missing_cost_entries', 'missing_cost_hours'], 0.0);
    $byMonth = array_fill_keys($months, $blank);
    $add = static function (string $month, string $row, float $v) use (&$byMonth): void {
        if (isset($byMonth[$month])) {
            $byMonth[$month][$row] += $v;
        }
    };

    $q = $pdo->prepare('SELECT * FROM time_entries WHERE cw_company_id = :c');
    $q->execute([':c' => $cwCompanyId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $row = finance_recap_hours_row($t['status'], $t['billable_option']);
        $add($t['month'], $row, (float) $t[$row === 'billed_hours' ? 'invoice_hours' : 'wip_hours']);
        $share = finance_recap_agreement_share($t);
        $add($t['month'], 'agr_labor', round((float) $t['actual_hours'] * FINANCE_RECAP_LABOR_COST * $share, 2));
        if ($t['hourly_cost'] === null) {
            if ((float) $t['actual_hours'] > 0) {
                $add($t['month'], 'missing_cost_entries', 1);
                $add($t['month'], 'missing_cost_hours', (float) $t['actual_hours']);
            }
            continue;
        }
        $cost = (float) $t['actual_hours'] * (float) $t['hourly_cost'];
        $add($t['month'], 'employee_cost', $cost);
        $add($t['month'], 'agr_cost', round($cost * $share, 2));
        $add($t['month'], 'agr_time', round($cost * $share, 2));
    }

    $agreementInvoices = [];
    $hasDownPayment = false;
    $q = $pdo->prepare('SELECT * FROM invoices WHERE cw_company_id = :c');
    $q->execute([':c' => $cwCompanyId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $i) {
        $add($i['month'], $i['type'] === 'creditmemo' ? 'credit_memos' : 'invoices', (float) $i['subtotal']);
        $add($i['month'], 'billed_expenses', (float) $i['expense_total']);
        $hasDownPayment = $hasDownPayment || $i['type'] === 'downpayment';
        if ($i['apply_to_type'] === 'agreement') {
            $agreementInvoices[(int) $i['id']] = ['month' => $i['month'], 'subtotal' => (float) $i['subtotal'], 'lines' => 0.0, 'one_off' => 0.0];
        }
    }

    $q = $pdo->prepare('SELECT p.*, i.month, i.apply_to_type FROM products p JOIN invoices i ON i.id = p.invoice_id WHERE i.cw_company_id = :c');
    $q->execute([':c' => $cwCompanyId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
        if ($p['billable_option'] !== 'donotbill') {
            $add($p['month'], 'billed_products', (float) $p['quantity'] * round((float) $p['unit_price'], 2));
            $add($p['month'], 'product_cost', (float) $p['quantity'] * round((float) $p['unit_cost'], 2));
        }
        if ($p['apply_to_type'] === 'agreement') {
            $price = $p['billable_option'] === 'donotbill' ? 0.0 : (float) $p['quantity'] * (float) $p['unit_price'];
            $agreementInvoices[(int) $p['invoice_id']]['lines'] += $price;
            if (finance_recap_is_one_off($p)) {
                $agreementInvoices[(int) $p['invoice_id']]['one_off'] += $price;
            } else {
                $add($p['month'], 'agr_cost', (float) $p['quantity'] * (float) $p['unit_cost']);
                if (in_array($p['part'], FINANCE_RECAP_LABOR_PARTS, true)) {
                    $add($p['month'], 'agr_line_labor', (float) $p['quantity'] * (float) $p['unit_cost']);
                }
            }
        }
    }
    foreach ($agreementInvoices as $i) {
        // The lines' unrounded sum is what ConnectWise shows; a flat-fee agreement has no lines adding up to it.
        $add($i['month'], 'agr_revenue', (abs($i['lines'] - $i['subtotal']) < 1 ? $i['lines'] : $i['subtotal']) - $i['one_off']);
        // Prepaid with a down payment: the invoice comes out near $0 while the prepayment is drawn down.
        if ($hasDownPayment && $i['lines'] - $i['subtotal'] >= 1) {
            $add($i['month'], 'agr_prepaid', $i['lines'] - $i['subtotal']);
        }
    }

    $q = $pdo->prepare('SELECT x.*, i.month AS invoice_month FROM expenses x LEFT JOIN invoices i ON i.id = x.invoice_id WHERE x.cw_company_id = :c');
    $q->execute([':c' => $cwCompanyId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) {
        if ($x['invoice_id'] !== null) {
            $add($x['invoice_month'] ?? $x['month'], 'expense_cost', (float) $x['amount']);
        }
        if ($x['agreement_id'] !== null) {
            $add($x['month'], 'agr_cost', (float) $x['agreement_amount']);
        }
    }

    return $byMonth;
}

/** Corrected agreement cost: ConnectWise's, with its time cost and the cost on labor lines replaced by hours x $90. */
function finance_recap_actual_cost(array $sums): float
{
    return $sums['agr_cost'] - $sums['agr_time'] - $sums['agr_line_labor'] + $sums['agr_labor'];
}

/** One customer's Recap: ['periods' => [key => label], 'billing' => [key => rows], 'agreements' => [key => rows], ...]. */
function finance_recap_build(PDO $pdo, int $cwCompanyId, ?string $today = null): array
{
    $today ??= finance_recap_today();
    $periods = finance_recap_periods($today);
    $byMonth = finance_recap_by_month($pdo, $cwCompanyId, $today);
    $blank = array_fill_keys(array_keys(reset($byMonth)), 0.0);
    $out = ['periods' => [], 'billing' => [], 'agreements' => [], 'actual' => [], 'missing_cost' => []];
    foreach ($periods as $key => [$label, $first, $last]) {
        $s = $blank;
        foreach ($byMonth as $m => $vals) {
            if ($m >= $first && $m <= $last) {
                foreach ($vals as $k => $v) {
                    $s[$k] += $v;
                }
            }
        }
        $revenue = $s['invoices'] + $s['credit_memos'];
        $totalCost = $s['employee_cost'] + $s['expense_cost'] + $s['product_cost'];
        $hours = ['billed_hours', 'agreement_hours', 'wip_hours', 'unapproved_hours', 'non_billable_hours', 'written_off_hours'];
        $out['periods'][$key] = $label;
        $out['billing'][$key] = array_map(static fn (float $v): float => round($v, 2) + 0.0, [
            'invoices' => $s['invoices'], 'credit_memos' => $s['credit_memos'], 'total' => $revenue,
        ] + array_intersect_key($s, array_flip($hours)) + [
            'total_hours' => array_sum(array_intersect_key($s, array_flip($hours))),
            'billed_expenses' => $s['billed_expenses'], 'billed_products' => $s['billed_products'],
            'revenue' => $revenue, 'employee_cost' => $s['employee_cost'], 'expense_cost' => $s['expense_cost'], 'product_cost' => $s['product_cost'],
            'total_cost' => $totalCost, 'gross_profit' => $revenue - $totalCost,
        ]) + ['margin' => finance_recap_margin($revenue, $totalCost)];
        $out['agreements'][$key] = [
            'revenue' => round($s['agr_revenue'], 2), 'cost' => round($s['agr_cost'], 2),
            'gross_profit' => round($s['agr_revenue'] - $s['agr_cost'], 2) + 0.0, 'margin' => finance_recap_margin($s['agr_revenue'], $s['agr_cost']),
        ];
        $earned = $s['agr_revenue'] + $s['agr_prepaid'];
        $spent = finance_recap_actual_cost($s);
        $out['actual'][$key] = [
            'prepaid' => round($s['agr_prepaid'], 2), 'revenue' => round($earned, 2), 'labor' => round($s['agr_labor'], 2), 'other_cost' => round($spent - $s['agr_labor'], 2) + 0.0, 'cost' => round($spent, 2),
            'gross_profit' => round($earned - $spent, 2) + 0.0, 'margin' => finance_recap_margin($earned, $spent),
        ];
        $out['missing_cost'][$key] = ['entries' => (int) $s['missing_cost_entries'], 'hours' => round($s['missing_cost_hours'], 2)];
    }
    return $out;
}

/* ------------------------------------------------------------------ alerts */
// Michael, 2026-12-28: "Let's go with your triggers for now and include them in the Briefing email."
// Completed months only: the current month looks better than it is until all its time is entered.

const FINANCE_RECAP_HOURS_JUMP = 1.25;   // last month's agreement hours vs the customer's usual month
const FINANCE_RECAP_HOURS_MIN_EXTRA = 5; // ... and at least this many more hours, so 1h -> 2h isn't an alert
const FINANCE_RECAP_HOURS_MIN_HISTORY = 3; // months of history needed before there is a "usual"

/** Why alerts can't be trusted right now, or null when they can. */
function finance_recap_alerts_blocked(PDO $pdo): ?string
{
    $s = $pdo->query("SELECT COUNT(*) AS n, SUM(synced_at IS NULL) AS never, SUM(synced_at < datetime('now', '-14 days')) AS stale FROM sync_jobs")->fetch(PDO::FETCH_ASSOC);
    if ((int) $s['n'] === 0 || (int) $s['never'] > 0) {
        return 'the Billing Recap has not finished its first sync';
    }
    return (int) $s['stale'] > 0 ? 'part of the Billing Recap has not synced in over two weeks' : null;
}

/**
 * The months an account's agreement is judged on: this year through last month (in January: all of last
 * year), or the last 12 months when it is billed once a year. Used by the Daily Digest alerts and the
 * Client Finance headlines, so both call the same accounts losing.
 */
function finance_recap_judged_period(bool $billedAnnually, string $today): array
{
    $lastMonth = (new DateTimeImmutable(substr($today, 0, 7) . '-01'))->modify('-1 month');
    $last = $lastMonth->format('Y-m');
    return [
        'from' => $billedAnnually ? $lastMonth->modify('-11 months')->format('Y-m') : $lastMonth->format('Y') . '-01',
        'to' => $last,
        'label' => $billedAnnually ? 'the last 12 months' : (substr($last, 5) === '12' ? 'all of ' . substr($last, 0, 4) : substr($last, 0, 4) . ' through ' . $lastMonth->format('M')),
    ];
}

/** Corrected agreement revenue, cost and labor for a run of months of finance_recap_by_month(). */
function finance_recap_actual_between(array $byMonth, string $from, string $to): array
{
    $s = ['revenue' => 0.0, 'cost' => 0.0, 'labor' => 0.0];
    foreach ($byMonth as $m => $v) {
        if ($m >= $from && $m <= $to) {
            $s['revenue'] += $v['agr_revenue'] + $v['agr_prepaid'];
            $s['cost'] += finance_recap_actual_cost($v);
            $s['labor'] += $v['agr_labor'];
        }
    }
    return $s;
}

/** No agreement revenue in the period: nothing to judge, so not a loss. */
function finance_recap_is_loss(array $s): bool
{
    return $s['revenue'] >= 0.005 && $s['revenue'] - $s['cost'] <= -0.005;
}

/**
 * One customer's alerts, or null:
 *   loss  -- agreement margin (corrected, see FINANCE_RECAP_LABOR_COST) below 0% this year through last month (in January: all of last year).
 *            A customer billed once a year is judged on the last 12 months instead, so the months between
 *            invoices don't read as losses. No agreement revenue in the period: nothing to judge.
 *   hours -- last month's Non-Billed Agreement Hours at least 25% (and 5 hours) above their average month
 *            over the 12 before it, counted from the first month they had any.
 */
function finance_recap_alerts(PDO $pdo, int $cwCompanyId, bool $billedAnnually, ?string $today = null): ?array
{
    $today ??= finance_recap_today();
    $lastMonth = (new DateTimeImmutable(substr($today, 0, 7) . '-01'))->modify('-1 month');
    $last = $lastMonth->format('Y-m');
    $byMonth = finance_recap_by_month($pdo, $cwCompanyId, $today);

    $p = finance_recap_judged_period($billedAnnually, $today);
    $s = finance_recap_actual_between($byMonth, $p['from'], $p['to']);
    $loss = !finance_recap_is_loss($s) ? null : [
        'period' => $p['label'], 'revenue' => round($s['revenue'], 2), 'cost' => round($s['cost'], 2),
        'amount' => round($s['cost'] - $s['revenue'], 2), 'margin' => finance_recap_margin($s['revenue'], $s['cost']),
    ];

    $history = [];
    $before = $lastMonth->modify('-12 months')->format('Y-m');
    foreach ($byMonth as $m => $v) {
        if ($m >= $before && $m < $last && ($history !== [] || $v['agreement_hours'] > 0)) {
            $history[] = $v['agreement_hours'];
        }
    }
    $hours = null;
    if (count($history) >= FINANCE_RECAP_HOURS_MIN_HISTORY) {
        $usual = array_sum($history) / count($history);
        $now = $byMonth[$last]['agreement_hours'];
        if ($now >= $usual * FINANCE_RECAP_HOURS_JUMP && $now - $usual >= FINANCE_RECAP_HOURS_MIN_EXTRA) {
            $hours = ['month' => $lastMonth->format('F'), 'hours' => round($now, 1), 'usual' => round($usual, 1), 'percent' => (int) round(($now / $usual - 1) * 100)];
        }
    }
    return $loss === null && $hours === null ? null : ['loss' => $loss, 'hours' => $hours];
}

/* ------------------------------------------------------------------ PeopleFirst member pricing */
// Michael, 2026-12-29: show what each PeopleFirst member price should be, given the agreement hours we
// actually spend. Same math as the PeopleFirst quote tool (computeManagedIT() in /app.js):
//   price per member = (support hours x hourly rate + $8 per managed phone) / members
// except the hours are the real Non-Billed Agreement Hours instead of the tool's minutes per device.
// Keep both numbers in step with the quote tool.

const FINANCE_RECAP_PF_PART = 'CBT-PF-MEMBER';
const FINANCE_RECAP_PF_RATE = 180.0;
const FINANCE_RECAP_PF_PHONE_FEE = 8.0;
const FINANCE_RECAP_PF_MONTHS = 12; // full months averaged, or since the agreement started
const FINANCE_RECAP_PF_STAFF_AUG = 'Staff Augmentation'; // sold on its own line, not in the member price

/**
 * null: not a PeopleFirst customer. Otherwise ['status' => 'ok', ...numbers], or a status saying why there
 * are none: no_members (no active member line), not_synced (price or start date not pulled yet),
 * no_history (no full month yet), time_missing (a month of time entries has never synced).
 */
function finance_recap_member_pricing(PDO $pdo, PDO $rel, int $customerId, ?string $today = null): ?array
{
    $today ??= finance_recap_today();
    $q = $rel->prepare('SELECT is_peoplefirst FROM customers WHERE id = :id');
    $q->execute([':id' => $customerId]);
    if (!(int) $q->fetchColumn()) {
        return null;
    }
    $q = $rel->prepare(
        'SELECT s.cw_agreement_id, s.qty, s.unit_price, a.start_date FROM customer_services s LEFT JOIN cw_sync_queue a ON a.agreement_id = s.cw_agreement_id
          WHERE s.customer_id = :id AND UPPER(s.product_identifier) = :part AND s.qty > 0 AND s.cw_agreement_id IS NOT NULL'
    );
    $q->execute([':id' => $customerId, ':part' => FINANCE_RECAP_PF_PART]);
    $lines = $q->fetchAll(PDO::FETCH_ASSOC);
    if ($lines === []) {
        return ['status' => 'no_members'];
    }
    $members = $monthly = 0.0;
    $agreements = [];
    $start = null;
    foreach ($lines as $l) {
        if ($l['unit_price'] === null || $l['start_date'] === null) {
            return ['status' => 'not_synced'];
        }
        $members += (float) $l['qty'];
        $monthly += (float) $l['qty'] * (float) $l['unit_price'];
        $agreements[(int) $l['cw_agreement_id']] = true;
        $start = $start === null ? $l['start_date'] : min($start, $l['start_date']);
    }
    $in = implode(',', array_keys($agreements)); // ints
    $phones = (float) $rel->query("SELECT COALESCE(SUM(qty), 0) FROM customer_services WHERE cw_agreement_id IN ($in) AND UPPER(product_identifier) LIKE 'CBT-MS-%-MDM'")->fetchColumn();

    // Full months only: the current one is still being entered, and a mid-month start isn't a whole month.
    $thisMonth = new DateTimeImmutable(substr($today, 0, 7) . '-01');
    $first = $thisMonth->modify('-' . FINANCE_RECAP_PF_MONTHS . ' months')->format('Y-m');
    $last = $thisMonth->modify('-1 month')->format('Y-m');
    $started = new DateTimeImmutable($start);
    $first = max($first, ($started->format('d') === '01' ? $started : $started->modify('first day of next month'))->format('Y-m'));
    $months = 0;
    for ($d = new DateTimeImmutable($first . '-01'); $d->format('Y-m') <= $last; $d = $d->modify('+1 month')) {
        $months++;
    }
    $base = ['members' => $members, 'price' => round($monthly / $members, 2)];
    if ($months === 0) {
        return ['status' => 'no_history'] + $base;
    }
    $q = $pdo->prepare("SELECT COUNT(*) FROM sync_jobs WHERE part = 'time' AND synced_at IS NOT NULL AND month BETWEEN :f AND :l");
    $q->execute([':f' => $first, ':l' => $last]);
    if ((int) $q->fetchColumn() < $months) {
        return ['status' => 'time_missing'] + $base;
    }

    $recentMonths = min(3, $months);
    $recentFrom = $thisMonth->modify("-$recentMonths months")->format('Y-m');
    $s = ['hours' => 0.0, 'recent' => 0.0, 'staff_aug' => 0.0];
    $byType = [];
    $q = $pdo->prepare("SELECT month, status, billable_option, wip_hours, work_type FROM time_entries WHERE agreement_id IN ($in) AND month BETWEEN :f AND :l");
    $q->execute([':f' => $first, ':l' => $last]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $hours = (float) $t['wip_hours'];
        if (strcasecmp($t['work_type'], FINANCE_RECAP_PF_STAFF_AUG) === 0) {
            $s['staff_aug'] += $hours;
            continue;
        }
        if (finance_recap_hours_row($t['status'], $t['billable_option']) !== 'agreement_hours') {
            continue; // No Charge and Do Not Bill time never counts against the customer (Michael, 2026-12-29)
        }
        $s['hours'] += $hours;
        $s['recent'] += $t['month'] >= $recentFrom ? $hours : 0.0;
        $type = $t['work_type'] !== '' ? $t['work_type'] : 'No work type';
        $byType[$type] = ($byType[$type] ?? 0.0) + $hours;
    }
    arsort($byType);
    $avg = $s['hours'] / $months;
    $covered = max(0.0, $monthly - $phones * FINANCE_RECAP_PF_PHONE_FEE) / FINANCE_RECAP_PF_RATE;
    $fair = ($avg * FINANCE_RECAP_PF_RATE + $phones * FINANCE_RECAP_PF_PHONE_FEE) / $members;
    return ['status' => 'ok'] + $base + [
        'level' => $avg > $covered * 1.05 ? 'under' : ($avg < $covered * 0.95 ? 'covered' : 'even'), // under = underpriced
        'months' => $months, 'from' => $first, 'to' => $last, 'rate' => FINANCE_RECAP_PF_RATE, 'phones' => $phones,
        'hours' => round($avg, 1), 'hours_covered' => round($covered, 1), 'recent_hours' => round($s['recent'] / $recentMonths, 1), 'recent_months' => $recentMonths,
        'price_from_hours' => round($fair, 2), 'monthly_change' => round($fair * $members - $monthly, 2),
        'cost_rate' => FINANCE_RECAP_LABOR_COST, 'cost_per_member' => round($avg * FINANCE_RECAP_LABOR_COST / $members, 2), 'profit' => finance_recap_margin($monthly, $avg * FINANCE_RECAP_LABOR_COST),
        'staff_aug_hours' => round($s['staff_aug'] / $months, 1),
        'work_types' => array_map(static fn (string $k): array => ['name' => $k, 'hours' => round($byType[$k] / $months, 1)], array_slice(array_keys($byType), 0, 3)),
    ];
}

/** (Revenue - Cost) / Revenue as a percentage; null when there is no revenue to divide by. */
function finance_recap_margin(float $revenue, float $cost): ?float
{
    return abs($revenue) < 0.005 ? null : round(($revenue - $cost) / $revenue * 100, 2);
}

/**
 * For matching our rows to the live Recap: the same records summed every way a row could plausibly be
 * defined, so a mismatch shows which definition ConnectWise uses.
 */
function finance_recap_diagnose(PDO $pdo, int $cwCompanyId, ?string $today = null): array
{
    $out = [];
    foreach (finance_recap_periods($today ?? finance_recap_today()) as $key => [$label, $first, $last]) {
        $run = static function (string $sql) use ($pdo, $cwCompanyId, $first, $last): array {
            $q = $pdo->prepare($sql);
            $q->execute([':c' => $cwCompanyId, ':f' => $first, ':l' => $last]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        };
        $timeCols = "t.status, t.billable_option, t.agreement_id IS NOT NULL AS on_agreement, t.invoice_id IS NOT NULL AS on_invoice, COUNT(*) AS n,
            ROUND(SUM(t.actual_hours), 2) AS actual, ROUND(SUM(t.wip_hours), 2) AS wip, ROUND(SUM(t.invoice_hours), 2) AS invoiced, ROUND(SUM(t.agreement_hours), 2) AS agreement,
            ROUND(SUM(t.actual_hours * t.hourly_cost), 2) AS cost_actual, ROUND(SUM(t.wip_hours * t.hourly_cost), 2) AS cost_wip, SUM(t.hourly_cost IS NULL) AS no_cost";
        $out[$key] = [
            'label' => $label,
            'time_by_work_date' => $run("SELECT $timeCols FROM time_entries t WHERE t.cw_company_id = :c AND t.month BETWEEN :f AND :l GROUP BY 1, 2, 3, 4"),
            'time_by_invoice_date' => $run("SELECT $timeCols FROM time_entries t JOIN invoices i ON i.id = t.invoice_id WHERE t.cw_company_id = :c AND i.month BETWEEN :f AND :l GROUP BY 1, 2, 3, 4"),
            'invoices' => $run('SELECT type, apply_to_type, status, COUNT(*) AS n, ROUND(SUM(total), 2) AS total, ROUND(SUM(subtotal), 2) AS subtotal, ROUND(SUM(sales_tax), 2) AS tax, ROUND(SUM(service_total), 2) AS service,
                ROUND(SUM(expense_total), 2) AS expense, ROUND(SUM(product_total), 2) AS product, ROUND(SUM(agreement_amount), 2) AS agreement_amount FROM invoices WHERE cw_company_id = :c AND month BETWEEN :f AND :l GROUP BY 1, 2, 3'),
            'products' => $run('SELECT i.apply_to_type, p.agreement_id IS NOT NULL AS on_agreement, p.billable_option, COUNT(*) AS n, ROUND(SUM(p.quantity * p.unit_price), 2) AS price, ROUND(SUM(p.quantity * p.unit_cost), 2) AS cost
                FROM products p JOIN invoices i ON i.id = p.invoice_id WHERE i.cw_company_id = :c AND i.month BETWEEN :f AND :l GROUP BY 1, 2, 3'),
            'expenses_by_date' => $run('SELECT status, billable_option, agreement_id IS NOT NULL AS on_agreement, invoice_id IS NOT NULL AS on_invoice, COUNT(*) AS n, ROUND(SUM(amount), 2) AS amount FROM expenses WHERE cw_company_id = :c AND month BETWEEN :f AND :l GROUP BY 1, 2, 3, 4'),
        ];
    }
    return $out;
}

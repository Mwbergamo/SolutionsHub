<?php
/**
 * relationships/api/db.php
 *
 * Opens (and, on first run, creates + seeds) the Relationships dashboard's
 * SQLite database. This is a separate, self-contained mini-app from the
 * main SolutionsHub quoting tool — it needs real accounts and durable,
 * shared-across-users state (checklist checkboxes + timestamps), which the
 * static SolutionsHub SPA has no concept of.
 *
 * The database file lives in relationships/data/, which is:
 *   - listed in .gitignore (it's runtime data, not source — a `git pull`
 *     deploy must never overwrite or wipe it)
 *   - blocked from direct HTTP access by relationships/data/.htaccess
 *     (same "Deny from all" treatment as the repo's .git folder)
 *
 * Every other relationships/api/*.php file starts with:
 *   require __DIR__ . '/db.php';
 *   $pdo = relationships_db();
 */

declare(strict_types=1);

require_once __DIR__ . '/catalog.php';

function relationships_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $dataDir = __DIR__ . '/../data';
    if (!is_dir($dataDir)) {
        mkdir($dataDir, 0770, true);
    }
    $dbPath = $dataDir . '/relationships.sqlite';
    $isNew = !is_file($dbPath);

    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    // Added 2026-11-16 -- this is the one db.php in the whole app that was
    // missing this (client-finance/api/db.php, commissions/api/db.php and
    // marketing/api/db.php all already set it). relationships.sqlite is the
    // busiest file in SolutionsHub by far: half a dozen ConnectWise sync
    // jobs (billing/tickets/contacts/opportunity/YTD billing -- see the
    // connectwise-*-sync-core.php files) write to it, while myday/api/
    // digest.php, client-finance's gauges, and marketing's own company
    // search (marketing/api/outreach.php's company_search action, which opens
    // THIS file, not marketing's own db) all read it on every request. In
    // WAL mode a reader doesn't normally block a writer, but a momentary
    // exclusive lock (e.g. a sync job's own transaction, or a WAL
    // checkpoint) can still collide with one -- and with no busy_timeout
    // set, SQLite returns SQLITE_BUSY immediately instead of retrying,
    // which PDO throws as an exception. That's what Michael was hitting in
    // Marketing's company search ("very flakey... works 1% of the time"):
    // a genuine, intermittent SQLITE_BUSY on THIS file, previously masked
    // as "No companies match" (see marketing/app.js's company-search error
    // banner fix, same commit) and now, with this, far less likely to
    // happen at all -- 8s matches the retry window the other three db.php
    // files already use.
    $pdo->exec('PRAGMA busy_timeout = 8000');

    relationships_migrate($pdo);

    if ($isNew) {
        relationships_seed_mock_data($pdo);
    }

    return $pdo;
}

function relationships_migrate(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS crc_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);

    // Manual "this device belongs to this person" links made on the Asset Assignments page. They override the
    // IT Glue contact and the Automate last-user match. device_id / contact_id are IT Glue ids (a configuration and
    // a contact in that customer's IT Glue organization); the names are kept so a deleted IT Glue record still reads.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS asset_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL,
            device_id INTEGER NOT NULL,
            device_name TEXT NOT NULL DEFAULT '',
            contact_id INTEGER NOT NULL,
            contact_name TEXT NOT NULL DEFAULT '',
            linked_by TEXT NOT NULL DEFAULT '',
            linked_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE (customer_id, device_id)
        )
    SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            connectwise_id TEXT,
            name TEXT NOT NULL,
            is_mock INTEGER NOT NULL DEFAULT 1,
            is_peoplefirst INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    relationships_add_column_if_missing($pdo, 'customers', 'is_peoplefirst', 'INTEGER NOT NULL DEFAULT 0');
    // PeopleFirst quarterly risk-assessment / monthly client-checkin
    // tracking -- only meaningful when is_peoplefirst = 1, but kept on the
    // customers row itself (rather than a separate table) since each
    // customer only ever has ONE "most recent" checkin and ONE "most
    // recent" risk scan; history of past ones isn't tracked.
    relationships_add_column_if_missing($pdo, 'customers', 'last_client_checkin_at', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customers', 'last_client_checkin_by', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customers', 'last_risk_scan_at', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customers', 'last_risk_scan_by', 'TEXT');
    // Set when a customer's active Voice Agreement (ConnectWise agreement
    // type 66) is "empty" -- zero active additions. That's how CodeBlue
    // represents a manufacturer-hosted phone platform (e.g. Zultys Hosted)
    // that CBT doesn't sell services against: the agreement exists so the
    // relationship is on record, but there's nothing to sync. Used to
    // suppress VoIP/phone cross-sell for these customers (see
    // connectwise-sync-core.php, customers.php, checklist.php).
    relationships_add_column_if_missing($pdo, 'customers', 'voip_hosted_elsewhere', 'INTEGER NOT NULL DEFAULT 0');
    relationships_add_column_if_missing($pdo, 'customers', 'voip_hosted_agreement_name', 'TEXT');
    // Set when this customer row came from the Prospect sync (a real
    // ConnectWise Company with Active/Delinquent/Special Info status and
    // no Vendor type) rather than from an active agreement -- i.e. it has
    // zero recorded services and is a full cross-sell opportunity across
    // every pillar, not just some. Added 2026-09-10 per Michael. Always 0
    // for a customer with any real synced services -- see
    // connectwise-sync-core.php (clears it whenever it upserts a customer
    // from an actual agreement) and connectwise-prospect-sync-core.php
    // (only ever sets it on a customer with zero customer_services rows).
    relationships_add_column_if_missing($pdo, 'customers', 'is_prospect_only', 'INTEGER NOT NULL DEFAULT 0');
    // Company Status classification -- added 2026-09-26, per Michael:
    // "Currently we call active customers anyone with an agreement. I need
    // to expand that to include customers in the following statuses,
    // leaving the rest to Prospects... I want to add another block for
    // Residential customers." cw_status_name is the raw live ConnectWise
    // Company status name (e.g. "Active", "Inactive-still approved",
    // "Residential"), refreshed on every Company Status sync run --
    // connectwise-prospect-sync-core.php's relationships_cw_classify_company_bucket()
    // is the one place that decides Active vs Prospect vs Residential from
    // it, and the front-page per-status toggle filters (app.js) read this
    // column directly so a rep can slice by the exact live status rather
    // than just the three-way bucket. is_residential mirrors
    // is_prospect_only's existing pattern (a stored, reset-then-recomputed
    // flag, not derived on every read) -- and, per Michael's explicit
    // answer, wins over is_prospect_only/a real agreement: a company whose
    // ConnectWise status is literally "Residential" always lands in the
    // new Residential block, even if it also has real synced services.
    relationships_add_column_if_missing($pdo, 'customers', 'cw_status_name', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customers', 'is_residential', 'INTEGER NOT NULL DEFAULT 0');
    // cw_bucket -- added 2026-10-05, per Michael ("CodeBlue has 476 Active
    // clients ... Prospects = Inactive / Inactive-still approved ... Residential
    // = Residential"). The ONE stored answer to "which list is this company
    // in?", written only by the Company Status sync
    // (connectwise-prospect-sync-core.php) from the live ConnectWise Company
    // Status + Vendor type: 'active' | 'prospect' | 'residential' |
    // 'excluded' (any other status, a Vendor, or demo data -- hidden from
    // every Relationships list and count). NULL = not classified yet (a
    // customer the Agreement sync just created, until the next Company
    // Status sync run); treated like 'active' by readers, same as before.
    relationships_add_column_if_missing($pdo, 'customers', 'cw_bucket', 'TEXT');
    // 'monthly' (default) or 'annual' -- set by the Monthly Billing sync
    // (connectwise-billing-sync-core.php) when a customer's normal
    // trailing-6-month Agreement-invoice window comes back entirely $0 but
    // a wider 3-year check finds real Agreement billing anyway (e.g. one
    // large invoice a year, in one month, like Evolution Divorce & Family
    // Law -- see claude/relationships-annual-billing-cadence.md). Read by
    // relationships_cw_billing_stored_series() to decide whether to read
    // customer_monthly_billing (6 months) or customer_yearly_billing (3
    // years) for this customer's Monthly Billing panel. Recomputed from
    // scratch on every billing sync run, same as is_peoplefirst/
    // is_prospect_only above, so a customer whose billing pattern changes
    // isn't stuck on a stale cadence forever.
    relationships_add_column_if_missing($pdo, 'customers', 'billing_cadence', "TEXT NOT NULL DEFAULT 'monthly'");

    // Whether this customer has had any real Agreement-invoice billing
    // within roughly the last 2-3 years -- added 2026-09-27, per Michael's
    // request that the OutGrow 60+-days-stale list only ever include
    // customers who've actually had billable service recently, "It's not
    // a prospecting list." Set by the Monthly Billing sync
    // (connectwise-billing-sync-core.php) from data that sync already
    // fetches (the trailing-6-month total, or the existing 3-year
    // annual-cadence check when that's $0) -- no new ConnectWise field or
    // API call. Recomputed from scratch on every billing sync run, same
    // pattern as billing_cadence directly above.
    relationships_add_column_if_missing($pdo, 'customers', 'has_recent_billing', 'INTEGER NOT NULL DEFAULT 0');

    // One row per active ConnectWise agreement addition (mocked for now —
    // `source` distinguishes seeded sample rows from anything a future real
    // ConnectWise sync writes). pillar_id/service_id match SolutionsHub's
    // own PILLARS catalog ids exactly, so the dashboard and the Solutions
    // Hub deep-links always agree on what a "service" is.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_services (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            pillar_id TEXT NOT NULL,
            pillar_name TEXT NOT NULL,
            service_id TEXT NOT NULL,
            service_name TEXT NOT NULL,
            product_label TEXT NOT NULL,
            qty REAL NOT NULL DEFAULT 1,
            unit TEXT,
            source TEXT NOT NULL DEFAULT 'mock',
            cw_agreement_id INTEGER
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_customer_services_customer ON customer_services(customer_id)');
    relationships_add_column_if_missing($pdo, 'customer_services', 'cw_agreement_id', 'INTEGER');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_customer_services_cw_agreement ON customer_services(cw_agreement_id)');
    // The addition's ConnectWise product identifier (part number, e.g. CBT-MS-AV-EDR, PE-T125) --
    // added 2026-12-07 for the Cross-Sell Report's Managed IT recommendations, whose rules key on
    // part numbers (cross-sell-recs-core.php). Filled by the agreement sync; NULL until it next runs.
    relationships_add_column_if_missing($pdo, 'customer_services', 'product_identifier', 'TEXT');
    // The addition's price per unit, for PeopleFirst Member Pricing (finance-recap-core.php, 2026-12-29).
    relationships_add_column_if_missing($pdo, 'customer_services', 'unit_price', 'REAL');

    // Queue of ConnectWise agreements to (re)sync -- populated wholesale by
    // relationships_cw_sync_start(), drained in bounded batches by
    // relationships_cw_sync_step() so a single HTTP request (Bluehost's
    // execution-time limits) or a single cron run never has to process all
    // ~440 agreements in one shot. See connectwise-sync-core.php.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cw_sync_queue (
            agreement_id INTEGER PRIMARY KEY,
            agreement_type_id INTEGER NOT NULL,
            agreement_name TEXT NOT NULL DEFAULT '',
            company_cw_id TEXT NOT NULL,
            company_name TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            error_message TEXT,
            queued_at TEXT NOT NULL DEFAULT (datetime('now')),
            processed_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cw_sync_queue_status ON cw_sync_queue(status)');
    relationships_add_column_if_missing($pdo, 'cw_sync_queue', 'agreement_name', "TEXT NOT NULL DEFAULT ''");
    relationships_add_column_if_missing($pdo, 'cw_sync_queue', 'start_date', 'TEXT');

    // Small key/value table for sync run bookkeeping (started_at of the
    // current/most recent run, etc.) -- avoids a dedicated single-row table.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cw_sync_meta (
            key TEXT PRIMARY KEY,
            value TEXT
        )
    SQL);

    // Nightly-synced Monthly Billing series (per-customer "YYYY-MM" =>
    // dollar total, from Agreement-generated invoices) -- see
    // connectwise-billing-sync-core.php. Added 2026-09-10 per Michael: the
    // 6-month chart moved from a live-per-dashboard-open ConnectWise query
    // to this nightly sync (same cadence as the agreement/addition sync),
    // while Service Tickets YTD stayed live since that's the kind of
    // number a CRC wants as-of-right-now on a call. One row per
    // (customer, month) -- a full sync just overwrites each month's total,
    // it doesn't accumulate history beyond what's queried each run.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_monthly_billing (
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            month TEXT NOT NULL,
            total REAL NOT NULL DEFAULT 0,
            synced_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (customer_id, month)
        )
    SQL);

    // Annual-cadence counterpart to customer_monthly_billing above -- added
    // 2026-09-15 per Michael: "For accounts that are only being billed
    // annually, I want to see their last 3 years of billings, just like
    // the last 3 months for normal monthly customers." Only ever written
    // for a customer whose billing_cadence (customers table, above) is
    // 'annual' -- see connectwise-billing-sync-core.php. Kept as its own
    // table (year keys, not reused "YYYY" rows inside
    // customer_monthly_billing) specifically so the portfolio-wide Monthly
    // Billing gauge (dashboard.php's `SELECT month, SUM(total) ... FROM
    // customer_monthly_billing GROUP BY month`) can never accidentally mix
    // an annual lump sum into a monthly total -- that gauge and this table
    // are completely untouched by the annual-cadence feature.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_yearly_billing (
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            year TEXT NOT NULL,
            total REAL NOT NULL DEFAULT 0,
            synced_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (customer_id, year)
        )
    SQL);

    // "Dollars Billed YTD" per customer -- added 2026-10-22 per Michael's
    // "Top 50" clients request (see claude/relationships-top-50-clients.md
    // and connectwise-ytd-billing-sync-core.php). Deliberately NOT the
    // same data as customer_monthly_billing/customer_yearly_billing above:
    // those two are Agreement-invoices only (applyToType contains
    // "Agreement"), which is the right scope for a recurring-revenue
    // trend chart but would silently exclude one-off product/service
    // invoices from a "who are our biggest clients by total dollars
    // billed" ranking. This table instead sums EVERY non-void, Closed
    // invoice (any applyToType) for the current calendar year, one row
    // per customer -- see relationships_cw_ytd_billing_sync(). Only ever
    // holds the CURRENT year's row per customer (the sync deletes and
    // reinserts year = date('Y') every run); `year` is kept as a column
    // rather than assumed so a future year's data never silently collides
    // with a stale prior year's row still sitting in the table.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_ytd_billing (
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            year TEXT NOT NULL,
            total REAL NOT NULL DEFAULT 0,
            synced_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (customer_id, year)
        )
    SQL);

    // Queue of customers to (re)pull billing for -- same start()/step()
    // shape and reasoning as cw_sync_queue, but keyed by customer (one
    // /finance/invoices call covers a customer's whole 6-month series)
    // rather than by agreement.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cw_billing_sync_queue (
            customer_id INTEGER PRIMARY KEY,
            connectwise_id TEXT NOT NULL,
            company_name TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            error_message TEXT,
            queued_at TEXT NOT NULL DEFAULT (datetime('now')),
            processed_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cw_billing_sync_queue_status ON cw_billing_sync_queue(status)');

    // Queue of ConnectWise Companies to (re)sync as pure prospects -- added
    // 2026-09-10 per Michael, so Relationship Coordinators can see (and
    // market every service to) companies that have a real, active-ish
    // relationship with CBT in ConnectWise but no recurring Agreement of
    // any tracked type. Same start()/step() shape as the other two queues,
    // but everything a step needs (id + name) is already known from the one
    // company list call in start() -- unlike agreements/billing, no further
    // per-item ConnectWise round-trip is needed in step(), just a DB
    // upsert. See connectwise-prospect-sync-core.php.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cw_prospect_sync_queue (
            connectwise_id TEXT PRIMARY KEY,
            company_name TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            error_message TEXT,
            queued_at TEXT NOT NULL DEFAULT (datetime('now')),
            processed_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cw_prospect_sync_queue_status ON cw_prospect_sync_queue(status)');
    // Carries the live ConnectWise Company status name from start() (one
    // /company/companies list call) through to step() (pure DB work, no
    // further ConnectWise round-trip) -- added 2026-09-26 alongside the
    // customers.cw_status_name column above, same reasoning.
    relationships_add_column_if_missing($pdo, 'cw_prospect_sync_queue', 'cw_status_name', "TEXT NOT NULL DEFAULT ''");
    // 1 when the company has a Vendor type (excluded from every bucket) --
    // added 2026-10-05 so Vendors travel through the queue and get their
    // existing customer row hidden, rather than being silently skipped.
    relationships_add_column_if_missing($pdo, 'cw_prospect_sync_queue', 'is_vendor', 'INTEGER NOT NULL DEFAULT 0');

    // Front-page Primary Relationship Dashboard metrics -- added 2026-09-10
    // per Michael. Both the Service Ticket volume and Active Contact count
    // trends below reuse the exact "recent 3 months vs prior 3 months
    // average" definition already proven for Monthly Billing
    // (relationships_cw_activity_billing_series_from_totals(), reused
    // as-is against these two new byMonth maps) -- one consistent meaning
    // for "trend" everywhere in the app. Both are nightly-synced, not
    // live, for the same reason Monthly Billing moved off live: the front
    // page needs to render this for every customer at once, and a live
    // ConnectWise round-trip per customer per page load doesn't scale.
    relationships_add_column_if_missing($pdo, 'customers', 'ticket_count_ytd', 'INTEGER');
    relationships_add_column_if_missing($pdo, 'customers', 'active_contact_count', 'INTEGER');

    // Nightly-synced Service Ticket volume history (per-customer "YYYY-MM"
    // => ticket count opened that month, Professional Services boards
    // only -- same board condition as the live Service Tickets YTD query
    // in connectwise-activity.php). See connectwise-ticket-history-sync-core.php.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_ticket_count_history (
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            month TEXT NOT NULL,
            count INTEGER NOT NULL DEFAULT 0,
            synced_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (customer_id, month)
        )
    SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cw_ticket_history_sync_queue (
            customer_id INTEGER PRIMARY KEY,
            connectwise_id TEXT NOT NULL,
            company_name TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            error_message TEXT,
            queued_at TEXT NOT NULL DEFAULT (datetime('now')),
            processed_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cw_ticket_history_sync_queue_status ON cw_ticket_history_sync_queue(status)');

    // Nightly-synced Active Contact count history, same shape as ticket
    // history above. Contact tracking starts from this build's first sync
    // run -- there is no way to ask ConnectWise "how many active contacts
    // did this account have 6 months ago", so (per Michael, "start
    // tracking now") the 6-month trend simply has no real prior-period
    // data for its first ~3-6 months. The shared trend helper already
    // degrades gracefully for that case (percent: null, direction from
    // whatever recent data exists) -- see connectwise-contacts-sync-core.php.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_contact_count_history (
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            month TEXT NOT NULL,
            count INTEGER NOT NULL DEFAULT 0,
            synced_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (customer_id, month)
        )
    SQL);

    // Locally-synced ConnectWise contact roster (active contacts only --
    // see connectwise-contacts-sync-core.php) -- powers both the Active
    // Contact count above and searching the main customer search box by a
    // contact's first/last name or email (per Michael), resolving to that
    // contact's company. Replaced wholesale per customer on each sync run,
    // same as customer_services per agreement.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS contacts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            connectwise_contact_id TEXT NOT NULL,
            first_name TEXT NOT NULL DEFAULT '',
            last_name TEXT NOT NULL DEFAULT '',
            email TEXT,
            synced_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_contacts_customer ON contacts(customer_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_contacts_first_name ON contacts(first_name COLLATE NOCASE)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_contacts_last_name ON contacts(last_name COLLATE NOCASE)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_contacts_email ON contacts(email COLLATE NOCASE)');

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cw_contacts_sync_queue (
            customer_id INTEGER PRIMARY KEY,
            connectwise_id TEXT NOT NULL,
            company_name TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            error_message TEXT,
            queued_at TEXT NOT NULL DEFAULT (datetime('now')),
            processed_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cw_contacts_sync_queue_status ON cw_contacts_sync_queue(status)');

    // 7-step cross-sell checklist progress. One row per (customer, pillar,
    // missing service, step) — created on demand the first time a step is
    // touched, rather than pre-populated for every customer x every
    // missing service x 7 steps (which would be a huge amount of mostly-
    // empty rows). Absence of a row = step not started.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS checklist_progress (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            pillar_id TEXT NOT NULL,
            service_id TEXT NOT NULL,
            service_name TEXT NOT NULL,
            step_number INTEGER NOT NULL,
            completed_at TEXT,
            completed_by_user_id INTEGER REFERENCES crc_users(id),
            completed_by_name TEXT,
            UNIQUE(customer_id, pillar_id, service_id, step_number)
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_checklist_lookup ON checklist_progress(pillar_id, service_id, step_number)');

    // Audit trail for the ConnectWise Activity that checklist.php's 'set'
    // action tries to create in the customer's real ConnectWise record every
    // time a checklist step is newly checked off -- added 2026-09-11 per
    // Michael (see connectwise-activity-create.php). One row per attempt
    // (not per checklist_progress row -- unchecking then rechecking the same
    // step is a second genuine completion event and gets a second row here,
    // same as it gets a second real ConnectWise Activity). `status` is
    // 'created' or 'error' -- a failure here NEVER blocks or reverts the
    // checklist_progress save itself (Michael's explicit call), it's purely
    // a record of what ConnectWise did or didn't get, for spot-checking and
    // for a future "failed activities" admin view if that's ever wanted.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS checklist_cw_activity_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            pillar_id TEXT NOT NULL,
            service_id TEXT NOT NULL,
            step_number INTEGER NOT NULL,
            status TEXT NOT NULL,
            cw_activity_id TEXT,
            payload_variant TEXT,
            error_message TEXT,
            completed_by_user_id INTEGER REFERENCES crc_users(id),
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_checklist_cw_activity_log_customer ON checklist_cw_activity_log(customer_id)');

    // OutGrow Last Touch history -- added 2026-09-15 per Michael. One row
    // per touch date ever recorded for a customer (append-only -- nothing
    // here is ever UPDATEd or DELETEd, so "the current value" is always
    // just the newest row for that customer_id). Two kinds of row:
    //   - source = 'manual': a CRC picked a date and clicked Save
    //     (outgrow.php's 'set' action) -- set_by_user_id/set_by_name are
    //     that CRC, from relationships_require_login().
    //   - source = 'connectwise_seed': the ONE-TIME backfill of a value
    //     that already existed in ConnectWise's own "OutGrow Last Touch"
    //     Company custom field before this feature existed (per Michael:
    //     "count that as their first historical entry") -- only ever
    //     inserted when this customer has zero rows here yet, so it can
    //     only ever be the very first (oldest) row for a customer. See
    //     connectwise-outgrow.php. set_by_user_id is NULL for a seed row
    //     (nothing to attribute it to -- it predates this feature).
    // cw_push_status/cw_push_error record whether THIS row's value made it
    // into ConnectWise: NULL for a seed row (that's a read, not a write --
    // nothing was pushed), 'pushed' or 'error' for a manual row (see
    // connectwise-outgrow.php's relationships_cw_outgrow_write()). Same
    // "save locally regardless, never let a ConnectWise failure block or
    // revert the local save" posture as checklist_cw_activity_log above,
    // per Michael's standing instruction for this whole integration.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS outgrow_last_touch_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            touch_date TEXT NOT NULL,
            source TEXT NOT NULL DEFAULT 'manual',
            set_by_user_id INTEGER REFERENCES crc_users(id),
            set_by_name TEXT NOT NULL,
            cw_push_status TEXT,
            cw_push_error TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_outgrow_history_customer ON outgrow_last_touch_history(customer_id, id)');

    // "Current vendor if not CodeBlue" -- added 2026-09-15 per Michael's
    // Customer Meeting Capture request. One editable note PER PILLAR (not
    // per individual service -- confirmed via AskUserQuestion 2026-09-15):
    // which outside vendor a customer uses for that whole pillar, when
    // they're not sourcing it from CodeBlue. Single current value + who/when
    // last touched it -- same "value + updated_at + updated_by" shape as
    // customers.last_client_checkin_at/by (PeopleFirst), NOT a full history
    // log like outgrow_last_touch_history -- Michael only asked to "see the
    // last time it was updated," not a history list. UNIQUE(customer_id,
    // pillar_id) makes 'set' a plain upsert (delete+insert, same pattern
    // checklist_progress uses) rather than needing a separate lookup path.
    // No ConnectWise sync -- not mentioned in the request, unlike OutGrow
    // Last Touch.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS pillar_vendor_notes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            pillar_id TEXT NOT NULL,
            vendor_name TEXT NOT NULL DEFAULT '',
            updated_at TEXT,
            updated_by_user_id INTEGER REFERENCES crc_users(id),
            updated_by_name TEXT,
            UNIQUE(customer_id, pillar_id)
        )
    SQL);

    // Customer Meeting Capture -- added 2026-09-15 per Michael. A logged
    // meeting (subject, date, notes) against a customer, attributed to the
    // CRC who logged it. Each meeting also tries to create a ConnectWise
    // Activity under that customer's Company -- see
    // connectwise-meeting-activity.php -- using the SAME lookup/date/
    // fallback machinery connectwise-activity-create.php already built and
    // proved out for checklist-step completions ("following the same
    // format we use for the Check-list items," per Michael). cw_push_status/
    // cw_push_error/cw_activity_id record that attempt's outcome directly on
    // this row (rather than a separate log table, like
    // outgrow_last_touch_history does) -- one meeting, one Activity attempt,
    // nothing here is ever retried automatically.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_meetings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            subject TEXT NOT NULL,
            meeting_date TEXT NOT NULL,
            notes TEXT NOT NULL DEFAULT '',
            logged_by_user_id INTEGER REFERENCES crc_users(id),
            logged_by_name TEXT NOT NULL,
            cw_activity_id TEXT,
            cw_push_status TEXT,
            cw_push_error TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_customer_meetings_customer ON customer_meetings(customer_id, id DESC)');

    // To-do tasks logged under a meeting -- each ALSO tries to create its
    // own ConnectWise Activity, at CREATION time (confirmed via
    // AskUserQuestion 2026-09-15: "so we have historical references to
    // what's been done" reads as logging the assignment as it happens, not
    // waiting for completion -- unlike the cross-sell checklist, which only
    // fires on completion). Assignable to exactly one of the 7 fixed
    // roster names (relationships_todo_roster() in catalog.php).
    // assigned_to_user_id is nullable and OPTIMISTIC: it's filled in by
    // matching assigned_to_name against crc_users.name (case-insensitive)
    // at save time if that person has a Relationships login yet, but
    // assigned_to_name is always stored regardless -- registration is
    // self-service (auth.php's 'register' action, any @codebluetechnology.com
    // email) and a teammate who hasn't signed in yet must still be
    // assignable today, not block the meeting note. customer_id is
    // denormalized off the parent meeting (not just meeting_id) so the
    // global to-do dashboard and per-customer queries don't need a JOIN.
    // completed_at/by drives the strikethrough locally. 2026-09-17 UPDATE:
    // completing a task NOW also closes its ConnectWise Activity for real
    // (cw_close_status/cw_close_error below, migration further down) --
    // superseding the original "CW only fires once, at creation" design;
    // the Activity is created OPEN at add_task and closed here instead.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS meeting_tasks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            meeting_id INTEGER NOT NULL REFERENCES customer_meetings(id) ON DELETE CASCADE,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            description TEXT NOT NULL,
            assigned_to_user_id INTEGER REFERENCES crc_users(id),
            assigned_to_name TEXT NOT NULL,
            created_by_user_id INTEGER REFERENCES crc_users(id),
            created_by_name TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            completed_at TEXT,
            completed_by_user_id INTEGER REFERENCES crc_users(id),
            completed_by_name TEXT,
            cw_activity_id TEXT,
            cw_push_status TEXT,
            cw_push_error TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_meeting_tasks_meeting ON meeting_tasks(meeting_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_meeting_tasks_customer ON meeting_tasks(customer_id, id DESC)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_meeting_tasks_assignee ON meeting_tasks(assigned_to_name, completed_at)');

    // General (customer-level, not meeting-tied) to-dos -- added 2026-10-15 per Michael: a
    // to-do count card on each customer portal page next to Service Tickets YTD, merged in the
    // drill-down with meeting_tasks (tagged "from meeting"). Deliberately a SEPARATE table from
    // meeting_tasks rather than making meeting_id nullable there -- keeps meeting_tasks' existing
    // queries/indexes untouched and keeps a general to-do's lifecycle (removable, reassignable)
    // from leaking onto meeting to-dos, which still only support create/complete. Same create/close
    // ConnectWise Activity workflow as meeting_tasks (relationships_cw_create_task_activity() /
    // relationships_cw_close_activity(), both in connectwise-meeting-activity.php /
    // connectwise-activity-create.php) -- reassign and remove are LOCAL ONLY, no ConnectWise call,
    // per Michael: "the same workflow as meeting to-do's where the create and close activities in
    // CWM" (only those two touch ConnectWise). removed_at/by is a soft-delete (AskUserQuestion
    // 2026-10-15: removing a to-do with a live Activity also closes that Activity, same
    // relationships_cw_close_activity() call set_task_done already uses, so nothing is left open
    // in ConnectWise just because it got removed here) -- the row stays for history, just filtered
    // out of every list query. assigned_to_name is the same fixed 7-name roster as meeting to-dos
    // (relationships_todo_roster()) -- AskUserQuestion 2026-10-15 confirmed no broader assignee set
    // is needed yet.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS general_todos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            description TEXT NOT NULL,
            assigned_to_user_id INTEGER REFERENCES crc_users(id),
            assigned_to_name TEXT NOT NULL,
            created_by_user_id INTEGER REFERENCES crc_users(id),
            created_by_name TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            due_date TEXT,
            completed_at TEXT,
            completed_by_user_id INTEGER REFERENCES crc_users(id),
            completed_by_name TEXT,
            removed_at TEXT,
            removed_by_user_id INTEGER REFERENCES crc_users(id),
            removed_by_name TEXT,
            cw_activity_id TEXT,
            cw_push_status TEXT,
            cw_push_error TEXT,
            cw_close_status TEXT,
            cw_close_error TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_general_todos_customer ON general_todos(customer_id, id DESC)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_general_todos_assignee ON general_todos(assigned_to_name, completed_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_general_todos_open ON general_todos(customer_id, removed_at, completed_at, due_date)');

    // Cross-app "Add to Favorites" (added 2026-10-15 per Michael) -- a rep on ANY SolutionsHub
    // app (root Solutions Creator, this Relationships dashboard, Register, Rate Sheet, ...) can
    // star the page they're on; it shows as a quick link in a new left-hand sidebar on the root
    // Overview screen. Lives here (not a new per-app table) because every app already shares this
    // one login session (crc_users -- see _util.php's relationships_current_user()) and the root
    // app already calls into relationships/api/* for Saved Solutions (solution-save.js), so this
    // is the established shared backend, not a new piece of infrastructure. url is whatever that
    // app's own deep-link looks like (e.g. "relationships/?cw_company=123",
    // "relationships/?view=report&section=sales") -- just a bookmark, no snapshot of in-progress
    // state (AskUserQuestion 2026-10-15). UNIQUE(user_id, url) so starring the same page twice is
    // a no-op, not a duplicate row.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS favorites (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES crc_users(id),
            app TEXT NOT NULL,
            label TEXT NOT NULL,
            url TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE(user_id, url)
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_favorites_user ON favorites(user_id, created_at)');

    // Rep-based territory filtering -- added 2026-09-16 per Michael. Every
    // ConnectWise Company carries a `territory{id,name}` field (see
    // register/api/customers.php's research notes -- backed by a
    // /system/locations record); territory_name here is that record's
    // plain display name, kept as free text rather than a numeric id
    // since this app never talks to /system/locations directly. Synced by
    // connectwise-territory-sync-core.php from an UNFILTERED company list
    // (every status, every type -- unlike the Prospect sync's filtered
    // one) so a customer never silently loses its territory tag just
    // because its ConnectWise status isn't one the Prospect sync's filter
    // happens to match. NULL for a mock customer, or a real one that
    // hasn't been through a territory sync yet.
    relationships_add_column_if_missing($pdo, 'customers', 'territory_name', 'TEXT');
    // Client Coordinator (2026-12-11, per Michael): the member(s) on the ConnectWise Company's Team tab
    // with the "Client Coordinator" team role, written by the territory sync (connectwise-territory-sync-core.php).
    // NULL = none on the Team tab (or never synced). Several coordinators are joined with ", ".
    relationships_add_column_if_missing($pdo, 'customers', 'coordinator_name', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customers', 'coordinator_identifier', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customers', 'coordinator_synced_at', 'TEXT');

    // Which CRC (by email -- matched against the shared Microsoft 365
    // session, see auth/session.php and relationships_allowed_territories()
    // in territory-access.php) is restricted to which territory. A CRC
    // with zero rows here sees every customer, unrestricted -- this table
    // is an allow-list of RESTRICTIONS, not a roster of every rep. One row
    // per (email, territory), so a rep covering several territories (e.g.
    // Moe Okeilli's three) just gets several rows. email is stored
    // lowercased; territory_name should match customers.territory_name
    // exactly (territory-admin.php's picker lists the real synced values
    // to avoid a typo silently hiding every customer from a rep).
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS crc_territory_reps (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL,
            territory_name TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE(email, territory_name)
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_crc_territory_reps_email ON crc_territory_reps(email)');

    // Queue for the territory sync -- same start()/step() shape as every
    // other ConnectWise sync in this file, for the same Bluehost
    // execution-time reason. Unlike cw_prospect_sync_queue this is never
    // filtered by status/type: it's meant to tag EVERY company this
    // ConnectWise instance knows about, so start() does one unconditioned
    // /company/companies list.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cw_territory_sync_queue (
            connectwise_id TEXT PRIMARY KEY,
            company_name TEXT NOT NULL,
            territory_name TEXT,
            status TEXT NOT NULL DEFAULT 'pending',
            error_message TEXT,
            queued_at TEXT NOT NULL DEFAULT (datetime('now')),
            processed_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cw_territory_sync_queue_status ON cw_territory_sync_queue(status)');

    // Seed Michael's initial territory assignments (2026-09-16), so this
    // ships already configured rather than starting empty. INSERT OR
    // IGNORE -- harmless no-op on every later request once these exist;
    // Michael can edit/remove them from the Territory Admin screen from
    // here on, this is just the starting point.
    $seedTerritoryReps = $pdo->prepare(
        'INSERT OR IGNORE INTO crc_territory_reps (email, territory_name) VALUES (:email, :territory)'
    );
    foreach ([
        ['email' => 'csienko@codebluetechnology.com', 'territory' => 'Arcus + Chester Sienko'],
        ['email' => 'csienko@codebluetechnology.com', 'territory' => "Chester Sienko's Accounts"],
        ['email' => 'mokeilli@codebluetechnology.com', 'territory' => 'ITTS Trading (old accounts)'],
        ['email' => 'mokeilli@codebluetechnology.com', 'territory' => 'Moe Okeilli (new accounts)'],
        ['email' => 'mokeilli@codebluetechnology.com', 'territory' => 'Trey + Moe Okeilli'],
    ] as $seedRow) {
        $seedTerritoryReps->execute([':email' => $seedRow['email'], ':territory' => $seedRow['territory']]);
    }

    // Meeting to-do task email notifications -- added 2026-09-16 per
    // Michael ("the assigned rep needs to receive an email... when To-Do's
    // are created from meetings"). Same outcome-logging pattern as
    // cw_push_status/cw_push_error on this same table: the email attempt
    // never blocks or reverts the local task save (see task-email.php),
    // its outcome is just recorded here so a failure isn't silently lost.
    relationships_add_column_if_missing($pdo, 'meeting_tasks', 'email_status', 'TEXT');
    relationships_add_column_if_missing($pdo, 'meeting_tasks', 'email_error', 'TEXT');

    // Scheduled to-dos -- added 2026-09-16 per Michael ("I want to add the
    // ability to schedule to-dos with a date... show on a calendar in the
    // coordinator's list view"). Optional (per Michael, AskUserQuestion):
    // a to-do can be created with or without a due date; one left blank
    // just never appears on the calendar and is listed as "Unscheduled"
    // in the new per-coordinator to-do view instead. "YYYY-MM-DD", same
    // convention as OutGrow Last Touch and the meeting date field.
    relationships_add_column_if_missing($pdo, 'meeting_tasks', 'due_date', 'TEXT');

    // To-do Activity lifecycle split -- added 2026-09-17 per Michael: the
    // ConnectWise Activity is now created OPEN at task creation and only
    // closed (a separate PATCH, relationships_cw_close_activity()) when
    // the to-do is actually marked done, instead of being created
    // already-Closed regardless of real completion status. These record
    // that second, separate attempt's outcome the same way
    // cw_push_status/cw_push_error already record the create attempt.
    relationships_add_column_if_missing($pdo, 'meeting_tasks', 'cw_close_status', 'TEXT');
    relationships_add_column_if_missing($pdo, 'meeting_tasks', 'cw_close_error', 'TEXT');

    // Meeting editing -- added 2026-10-21 per Michael: "the ability to
    // edit an existing meeting after it's been saved." edited_at/
    // edited_by_name record the LAST edit only (value + who/when, same
    // shape as the pillar vendor notes feature -- not a full revision
    // history). Per Michael's explicit choice (AskUserQuestion), editing
    // a meeting also tries to PATCH the linked ConnectWise Activity (if
    // one exists from creation) to match -- cw_update_status/
    // cw_update_error record THAT attempt's outcome, kept separate from
    // cw_push_status/cw_push_error (which stay exactly as they were at
    // creation time, untouched by an edit).
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'edited_at', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'edited_by_name', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'cw_update_status', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'cw_update_error', 'TEXT');

    // Cross-sell step notes -- added 2026-09-23 per Michael: "add the
    // ability to click a small + icon next to each step for a rep to put
    // in their notes on any feedback from the customer as it relates to
    // that specific outreach step... capture the timestamp/date and rep
    // name along with their notes." One row per note, tagged to a single
    // checklist step (customer_id, pillar_id, service_id, step_number) --
    // NOT tied to checklist_progress by foreign key, since a note can be
    // added on a step that isn't checked off yet (or ever). Also used as
    // a lightweight audit trail for the Recycle action below (a system
    // note gets inserted here when a checklist is recycled), rather than
    // adding a separate log table for that one event.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS checklist_step_notes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            pillar_id TEXT NOT NULL,
            service_id TEXT NOT NULL,
            step_number INTEGER NOT NULL,
            note_text TEXT NOT NULL,
            created_by_user_id INTEGER REFERENCES crc_users(id),
            created_by_name TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_checklist_step_notes_lookup ON checklist_step_notes(customer_id, pillar_id, service_id)');

    // Cross-sell "Kill Opportunity" -- added 2026-09-23, the other half of
    // the same request as the notes table above ("Recycle in 180 days or
    // Kill Opportunity Button"). One row = this customer is permanently
    // excluded from this service's blanket cross-sell mechanism (the
    // Cross-Sell Report roster/queue) -- checked the same way activeSet
    // already is in relationships_missing_services_with_progress() below.
    // Deliberately NOT a delete of checklist_progress/notes -- killing an
    // opportunity is reversible (see checklist.php's 'kill' action, which
    // just deletes this row again), so nothing else is touched.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cross_sell_killed (
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            pillar_id TEXT NOT NULL,
            service_id TEXT NOT NULL,
            killed_at TEXT NOT NULL DEFAULT (datetime('now')),
            killed_by_user_id INTEGER REFERENCES crc_users(id),
            killed_by_name TEXT,
            PRIMARY KEY (customer_id, pillar_id, service_id)
        )
    SQL);

    // Cross-Sell Report: Managed IT recommendations (cross-sell-recs-core.php) -- added 2026-12-07
    // per Michael. A rep can mark any one recommendation "Not a fit" for a customer
    // (cross_sell_rec_status), or take the customer off the recommendations list entirely
    // (cross_sell_rec_removed). Both are reversible: undoing just deletes the row.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cross_sell_rec_status (
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            rec_key TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'not_fit',
            note TEXT,
            set_by_user_id INTEGER REFERENCES crc_users(id),
            set_by_name TEXT,
            set_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (customer_id, rec_key)
        )
    SQL);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cross_sell_rec_removed (
            customer_id INTEGER PRIMARY KEY REFERENCES customers(id) ON DELETE CASCADE,
            note TEXT,
            removed_by_user_id INTEGER REFERENCES crc_users(id),
            removed_by_name TEXT,
            removed_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);

    // Risk scan uploads -- added 2026-09-23 per Michael: a service team
    // member uploads a customer's risk-scan zip here; a rep downloads and
    // reviews it, then marks it reviewed (see risk-scans.php). reviewed_at
    // IS NULL is what makes an upload "unassigned" in the Global To-Do
    // Checklist (relationships_global_risk_scan_alerts() in meetings.php)
    // -- deliberately NOT a meeting_tasks row, since that table requires a
    // real meeting_id and one of the 7 fixed roster names (no true
    // "unassigned" state exists there). The uploaded file itself lives on
    // disk under data/risk-scans/<customer_id>/ (blocked from direct HTTP
    // access by data/.htaccess, same as the SQLite database) -- only this
    // table's stored_filename says where; original_filename is what the
    // rep sees and downloads as. 1-year retention/purge: see
    // risk-scan-purge.php (cPanel cron), which deletes both the row and
    // the file once uploaded_at is over a year old, regardless of review
    // status -- kept off the server before it fills the disk.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS risk_scans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            original_filename TEXT NOT NULL,
            stored_filename TEXT NOT NULL,
            size_bytes INTEGER NOT NULL,
            uploaded_by_user_id INTEGER REFERENCES crc_users(id),
            uploaded_by_name TEXT NOT NULL,
            uploaded_at TEXT NOT NULL DEFAULT (datetime('now')),
            reviewed_at TEXT,
            reviewed_by_user_id INTEGER REFERENCES crc_users(id),
            reviewed_by_name TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_risk_scans_customer ON risk_scans(customer_id, uploaded_at DESC)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_risk_scans_open ON risk_scans(reviewed_at, uploaded_at DESC)');

    // ConnectWise attachment tracking -- added 2026-09-23 per Michael: every
    // risk scan must ALSO be saved to the customer's Documents/attachments
    // in ConnectWise (risk-scans.php's relationships_risk_scan_push_to_cw()).
    // cw_upload_status: 'uploaded' | 'failed' | 'skipped' (no ConnectWise
    // company to attach to, e.g. a mock customer) | NULL (rows uploaded
    // before this existed -- treated as needing a push, see retry action).
    relationships_add_column_if_missing($pdo, 'risk_scans', 'cw_upload_status', 'TEXT');
    relationships_add_column_if_missing($pdo, 'risk_scans', 'cw_document_id', 'TEXT');
    relationships_add_column_if_missing($pdo, 'risk_scans', 'cw_upload_error', 'TEXT');
    relationships_add_column_if_missing($pdo, 'risk_scans', 'cw_uploaded_at', 'TEXT');

    // Self-assignment -- added 2026-09-24 per Michael: a rep can claim an
    // open risk-scan alert so it comes out of the shared/unassigned pool
    // and shows under their own name (risk-scans.php's 'assign'/'unassign'
    // actions). Deliberately NOT validated against relationships_todo_roster()
    // (catalog.php) the way meeting_tasks.assigned_to_name is -- this is a
    // literal "assign to myself" action open to any signed-in user, same
    // permission model as uploading/reviewing a scan, not a pick-one-of-7
    // assignment. assigned_to_user_id/name NULL = still in the general
    // (unassigned) pool.
    relationships_add_column_if_missing($pdo, 'risk_scans', 'assigned_to_user_id', 'INTEGER REFERENCES crc_users(id)');
    relationships_add_column_if_missing($pdo, 'risk_scans', 'assigned_to_name', 'TEXT');
    relationships_add_column_if_missing($pdo, 'risk_scans', 'assigned_at', 'TEXT');

    // Customer Documents -- added 2026-10-02 per Michael: a Documents section
    // under each company for Word docs, PDFs, spreadsheets and other
    // historical documents the CRCs need to see and share (documents.php).
    // Same storage + ConnectWise-attachment pattern as risk_scans, without
    // the review/assign columns and WITHOUT a retention purge. Files live on
    // disk under data/documents/<customer_id>/ (blocked from direct HTTP
    // access by data/.htaccess); only stored_filename says where.
    // cw_upload_status: 'uploaded' | 'failed' | 'skipped' | NULL.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_documents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            original_filename TEXT NOT NULL,
            stored_filename TEXT NOT NULL,
            category TEXT NOT NULL DEFAULT 'General',
            size_bytes INTEGER NOT NULL,
            uploaded_by_user_id INTEGER REFERENCES crc_users(id),
            uploaded_by_name TEXT NOT NULL,
            uploaded_at TEXT NOT NULL DEFAULT (datetime('now')),
            cw_upload_status TEXT,
            cw_document_id TEXT,
            cw_upload_error TEXT,
            cw_uploaded_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_customer_documents_customer ON customer_documents(customer_id, uploaded_at DESC)');

    // Saved Solutions -- added 2026-10-07 per Michael: a solution built in the Solutions Hub is saved
    // to a customer with its documents and images (solutions.php). state_json is the Hub's working
    // state so it can be reopened and edited; search_text feeds the central repository search.
    // Files on disk under data/solutions/<customer_id>/<solution_id>/ (blocked from direct HTTP by data/.htaccess).
    // solution_files.kind: 'attachment' (rep-added document/image) | 'camera_photo' (camera-layout photo; ref = photo id in state_json).
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_solutions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            name TEXT NOT NULL,
            pillars TEXT NOT NULL DEFAULT '[]',
            search_text TEXT NOT NULL DEFAULT '',
            state_json TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            created_by_user_id INTEGER REFERENCES crc_users(id),
            created_by_name TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT (datetime('now')),
            updated_by_user_id INTEGER REFERENCES crc_users(id),
            updated_by_name TEXT NOT NULL
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_customer_solutions_customer ON customer_solutions(customer_id, created_at DESC)');
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS solution_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            solution_id INTEGER NOT NULL REFERENCES customer_solutions(id) ON DELETE CASCADE,
            kind TEXT NOT NULL DEFAULT 'attachment',
            ref TEXT,
            original_filename TEXT NOT NULL,
            stored_filename TEXT NOT NULL,
            size_bytes INTEGER NOT NULL,
            uploaded_by_name TEXT NOT NULL,
            uploaded_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_solution_files_solution ON solution_files(solution_id)');

    // Saved-solution version history (2026-12-11): every "Update saved solution" first copies the
    // version it is about to replace here, so reps can look back at an earlier configuration and restore
    // it. Only the configuration (state_json) and its name/customer are kept per version -- attached files
    // and photos are not versioned. saved_at/saved_by_* are when that version was originally saved.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS solution_revisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            solution_id INTEGER NOT NULL REFERENCES customer_solutions(id) ON DELETE CASCADE,
            customer_id INTEGER,
            name TEXT NOT NULL,
            pillars TEXT NOT NULL DEFAULT '[]',
            state_json TEXT NOT NULL,
            saved_at TEXT NOT NULL,
            saved_by_user_id INTEGER,
            saved_by_name TEXT NOT NULL DEFAULT '',
            replaced_at TEXT NOT NULL DEFAULT (datetime('now')),
            replaced_by_name TEXT NOT NULL DEFAULT ''
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_solution_revisions_solution ON solution_revisions(solution_id, id DESC)');
    // Marked-up camera photos are also attached to the customer's ConnectWise company (solutions.php).
    relationships_add_column_if_missing($pdo, 'solution_files', 'cw_upload_status', 'TEXT');
    relationships_add_column_if_missing($pdo, 'solution_files', 'cw_document_id', 'TEXT');
    relationships_add_column_if_missing($pdo, 'solution_files', 'cw_upload_error', 'TEXT');

    // Solution -> ConnectWise project links: the solution's link posted as a Comment note on a pre-sales project.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS solution_cw_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            solution_id INTEGER NOT NULL REFERENCES customer_solutions(id) ON DELETE CASCADE,
            cw_project_id INTEGER NOT NULL,
            project_name TEXT NOT NULL DEFAULT '',
            cw_note_id TEXT,
            push_status TEXT NOT NULL DEFAULT 'pushed',
            push_error TEXT,
            linked_by_name TEXT NOT NULL,
            linked_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_solution_cw_links_solution ON solution_cw_links(solution_id)');

    // Solution -> ConnectWise Sell quote link (added 2026-10-14, Clyde -> Sell quote integration,
    // per Michael): same shape as solution_cw_links above, but for a Sell/CPQ quote instead of a
    // Manage project. One row per Sell quote created from a saved solution -- a solution can only
    // ever get ONE Sell quote today (the "Create Sell Quote" button disappears once one exists;
    // see relationships/api/sell.php), but this is a table (not columns on customer_solutions) so
    // a future "create another quote from this solution" doesn't need a schema change.
    //   sell_quote_id      the Sell/Quosal GUID (QuoteView.id), e.g. "q639275379732147962lFdRAxQ"
    //   sell_quote_number  the human quote number (QuoteView.quoteNumber), for display
    //   sell_quote_link    the full quote.dashboard deep link (built once, stored, never re-derived)
    //   template_kind      which template this came from ('peoplefirst' | 'proposal' | ...) -- see
    //                      RELATIONSHIPS_SELL_QUOTE_TEMPLATES in sell.php
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS solution_sell_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            solution_id INTEGER NOT NULL REFERENCES customer_solutions(id) ON DELETE CASCADE,
            sell_quote_id TEXT NOT NULL,
            sell_quote_number TEXT,
            sell_quote_link TEXT NOT NULL,
            template_kind TEXT NOT NULL,
            push_status TEXT NOT NULL DEFAULT 'created',
            push_error TEXT,
            linked_by_name TEXT NOT NULL,
            linked_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_solution_sell_links_solution ON solution_sell_links(solution_id)');

    // Zultys Call Experience Configurator, saved to a customer (call-experiences.php) -- added 2026-12-07
    // per Michael. The questionnaire is split into Sales Questions and Service Questions: Sales starts it
    // under a customer and saves, then hands it off; Service opens it, sees Sales' answers and finishes it.
    //   status      'sales' (Sales still answering) | 'service' (handed off, Service answering) | 'complete'
    //   state_json  every answer in the form, keyed by field name, plus the roster rows (call-experience.js)
    //   version     bumped on every save; a save must send the version it opened, so Sales and Service
    //               can't silently overwrite each other's answers
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS call_experiences (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            name TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'sales',
            state_json TEXT NOT NULL DEFAULT '{}',
            version INTEGER NOT NULL DEFAULT 1,
            sales_completed_at TEXT,
            sales_completed_by_name TEXT,
            service_completed_at TEXT,
            service_completed_by_name TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            created_by_user_id INTEGER REFERENCES crc_users(id),
            created_by_name TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT (datetime('now')),
            updated_by_user_id INTEGER REFERENCES crc_users(id),
            updated_by_name TEXT NOT NULL
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_call_experiences_customer ON call_experiences(customer_id, updated_at DESC)');

    // Per-rep customer-dashboard card layout (layout.php) -- 2026-10-07.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS user_dashboard_layouts (
            user_id INTEGER PRIMARY KEY,
            layout_json TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);

    // ---- Prospecting (prospecting.php / prospecting-agent.php) -- added
    // 2026-09-23 per Michael: a rep issues a "Prospect" command, a research
    // agent searches the public web, and the rep claims a candidate as a
    // ConnectWise Prospect with a 90-day clock.
    //   prospect_searches   one row per "Prospect" command (also the audit/
    //                       cost log: tokens + web searches used).
    //   prospect_candidates the 5-8 (plus skipped duplicate) businesses a
    //                       search found, with every contact field carrying
    //                       the URL it was found on, a deterministic
    //                       confidence score, and the later profile JSON.
    //   prospect_claims     one row per claimed prospect: who claimed it and
    //                       the 90-day deadline (warn-only -- nothing
    //                       changes automatically at day 90).
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS prospect_searches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER REFERENCES crc_users(id),
            user_name TEXT NOT NULL,
            industry TEXT,
            location_text TEXT,
            center_lat REAL,
            center_lng REAL,
            radius_miles INTEGER NOT NULL DEFAULT 150,
            status TEXT NOT NULL DEFAULT 'running',
            error TEXT,
            tokens_in INTEGER NOT NULL DEFAULT 0,
            tokens_out INTEGER NOT NULL DEFAULT 0,
            web_searches INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            completed_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_prospect_searches_user ON prospect_searches(user_id, created_at DESC)');

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS prospect_candidates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            search_id INTEGER NOT NULL REFERENCES prospect_searches(id) ON DELETE CASCADE,
            name TEXT NOT NULL,
            website TEXT,
            address_line1 TEXT,
            city TEXT,
            state TEXT,
            zip TEXT,
            phone TEXT,
            industry TEXT,
            employee_low INTEGER,
            employee_high INTEGER,
            employee_evidence TEXT,
            employee_source_url TEXT,
            summary TEXT,
            contact_first_name TEXT,
            contact_last_name TEXT,
            contact_title TEXT,
            contact_email TEXT,
            contact_phone TEXT,
            contact_profile_url TEXT,
            contact_name_source_url TEXT,
            contact_email_source_url TEXT,
            contact_phone_source_url TEXT,
            source_urls_json TEXT,
            lat REAL,
            lng REAL,
            distance_mi REAL,
            confidence INTEGER NOT NULL DEFAULT 0,
            confidence_tier TEXT NOT NULL DEFAULT 'Low',
            missing_json TEXT,
            dup_of TEXT,
            profile_json TEXT,
            profile_at TEXT,
            claimed_customer_id INTEGER REFERENCES customers(id),
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_prospect_candidates_search ON prospect_candidates(search_id, confidence DESC)');

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS prospect_claims (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL UNIQUE REFERENCES customers(id) ON DELETE CASCADE,
            candidate_id INTEGER REFERENCES prospect_candidates(id),
            claimed_by_user_id INTEGER REFERENCES crc_users(id),
            claimed_by_name TEXT NOT NULL,
            claimed_by_email TEXT,
            cw_member_id INTEGER,
            cw_company_id TEXT,
            cw_contact_id TEXT,
            claimed_at TEXT NOT NULL DEFAULT (datetime('now')),
            deadline_at TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'active'
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_prospect_claims_deadline ON prospect_claims(status, deadline_at)');

    // ---- Projects module (projects.php) -- added 2026-10-02 per Michael:
    // a new nav button listing every ConnectWise Project on the Pre-Sales
    // (id 45) / Services Projects (id 3) boards -- see
    // claude/relationships-projects-module-plan.md for the full request
    // and the live-probe findings these tables are built from. The project
    // list itself is never stored locally (fetched live from ConnectWise
    // every time the screen opens, same as Register's Pending Service
    // Tickets) -- these four tables are purely this app's own bookkeeping
    // keyed by cw_project_id, the one stable id ConnectWise gives us.

    // One row = this project currently has a Relationship Coordinator
    // assigned. Local-only, per Michael's explicit choice (AskUserQuestion,
    // 2026-10-01) -- no ConnectWise write. Mirrors risk_scans' assignment
    // columns, but as its own table (a project has no other local row to
    // hang this off of) keyed directly on cw_project_id -- INSERT OR
    // REPLACE to (re)assign, DELETE to unassign, so "no row" cleanly means
    // "unassigned" rather than needing nullable columns on a fixed PK.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS project_assignments (
            cw_project_id INTEGER PRIMARY KEY,
            assigned_to_user_id INTEGER REFERENCES crc_users(id),
            assigned_to_name TEXT NOT NULL,
            assigned_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);

    // The 5-step checklist's completion state. One row per (project, step)
    // -- delete-then-insert on toggle, same pattern as checklist_progress
    // above. Absence of a row = step not started. Step 5 ("Send the Team
    // Communication email") is included in the step range even though its
    // email template hasn't been supplied yet -- the checkbox itself isn't
    // blocked on that, only its email icon is.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS project_checklist_progress (
            cw_project_id INTEGER NOT NULL,
            step_number INTEGER NOT NULL,
            completed_at TEXT NOT NULL DEFAULT (datetime('now')),
            completed_by_user_id INTEGER REFERENCES crc_users(id),
            completed_by_name TEXT,
            PRIMARY KEY (cw_project_id, step_number)
        )
    SQL);

    // Step 4's "Input the date of the kickoff call with Service" -- its own
    // tiny table rather than a column on project_checklist_progress, since
    // it's a date VALUE (who's the kickoff with Service scheduled for),
    // not a completion timestamp, and needs to persist independently of
    // whether step 4's checkbox itself is ticked.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS project_kickoff_dates (
            cw_project_id INTEGER PRIMARY KEY,
            kickoff_date TEXT NOT NULL,
            set_by_user_id INTEGER REFERENCES crc_users(id),
            set_by_name TEXT,
            set_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);

    // Local audit log for every note a coordinator submits through the
    // Projects module's notes textbox -- kept IN ADDITION to the real
    // ConnectWise Project Note the same submit also tries to create
    // (projects.php's 'notes_add' action), because ConnectWise's own write
    // has a confirmed limitation: its `updatedBy` is always stamped from
    // this integration's shared API member ("Clyde"), never the actual
    // coordinator (confirmed live, project 1333, note id 4047 -- see the
    // plan doc). This table is the only place created_by_user_id is a
    // real, structured foreign key rather than a name baked into free
    // text. cw_push_status/cw_push_error record whether the ConnectWise
    // side succeeded, same fail-open spirit as Agreement sync's
    // agreement_warning / tax lookup's tax_warning -- a coordinator's note
    // is never lost locally even if the live push to ConnectWise fails.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS project_notes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            cw_project_id INTEGER NOT NULL,
            note_text TEXT NOT NULL,
            created_by_user_id INTEGER REFERENCES crc_users(id),
            created_by_name TEXT,
            cw_note_id TEXT,
            cw_push_status TEXT NOT NULL DEFAULT 'pending',
            cw_push_error TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_project_notes_lookup ON project_notes(cw_project_id, created_at DESC)');

    // Account Opportunity/Risk ranking -- added 2026-10-05 per Michael's
    // "routine recommendation agent" request: rank every account from
    // "Likely to Need Services" to "Account in Danger", surfaced on the
    // front-page Overview list. Three of the four signals (billing/ticket/
    // contact-count trend) already exist as derived, request-time math
    // over customer_monthly_billing/customer_ticket_count_history/
    // customer_contact_count_history -- no new storage needed for those.
    // The genuinely new signal is this one: how many of a customer's
    // recent Service Tickets needed more than one scheduled dispatch (a
    // repeat visit, or a missed appointment) -- Michael's own proxy for a
    // "customer-experience issue" that case notes alone can't surface.
    // cx_issue_ticket_count_90d is the per-customer rollup dashboard.php
    // reads to build the score; cx_issue_synced_at is null until this
    // customer has been through at least one real run of this sync, so the
    // UI can show "not yet synced" instead of a confirmed zero -- same
    // pattern as customer_monthly_billing's billing_synced_at.
    relationships_add_column_if_missing($pdo, 'customers', 'cx_issue_ticket_count_90d', 'INTEGER NOT NULL DEFAULT 0');
    relationships_add_column_if_missing($pdo, 'customers', 'cx_issue_synced_at', 'TEXT');

    // Duplicate-customer management (2026-10-13, api/duplicates-admin.php).
    // ConnectWise can hold several companies with the same name; each syncs
    // as its own customers row. A hidden duplicate keeps its row (nothing is
    // deleted) but is skipped by every sync stage, lists, search and the
    // Ticket -> OutGrow matcher. The override table is keyed by the
    // ConnectWise company id so a re-sync can never un-hide it.
    relationships_add_column_if_missing($pdo, 'customers', 'is_duplicate_hidden', 'INTEGER NOT NULL DEFAULT 0');
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_duplicate_overrides (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL,
            hidden_connectwise_id TEXT,
            keeper_customer_id INTEGER NOT NULL,
            keeper_connectwise_id TEXT,
            prev_bucket TEXT,
            prev_is_prospect_only INTEGER NOT NULL DEFAULT 0,
            prev_is_residential INTEGER NOT NULL DEFAULT 0,
            created_by TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_dup_override_customer ON customer_duplicate_overrides(customer_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_dup_override_cw ON customer_duplicate_overrides(hidden_connectwise_id)');
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_duplicate_dismissals (
            group_key TEXT PRIMARY KEY,
            dismissed_by TEXT,
            dismissed_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);

    // One row per Service Ticket seen in the trailing 90-day window (see
    // connectwise-opportunity-sync-core.php) -- kept at ticket granularity,
    // not just a per-customer count, specifically so the dashboard can
    // show a coordinator WHICH tickets triggered the flag (summary, date,
    // how many scheduled dispatches) rather than just a bare number, same
    // "always show the real underlying data" principle as every other
    // badge/trend in this app. Replaced wholesale per customer on each
    // sync run -- a ticket that ages out of the 90-day window or gets
    // re-evaluated at a lower count simply isn't re-inserted.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS ticket_dispatch_counts (
            cw_ticket_id INTEGER PRIMARY KEY,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            ticket_summary TEXT NOT NULL DEFAULT '',
            date_entered TEXT,
            schedule_entry_count INTEGER NOT NULL DEFAULT 0,
            is_cx_issue INTEGER NOT NULL DEFAULT 0,
            synced_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ticket_dispatch_counts_customer ON ticket_dispatch_counts(customer_id)');

    // Queue for the new sync stage -- same start()/step() shape, and the
    // same (customer_id, connectwise_id, company_name, status,
    // error_message) shape, as every other per-customer sync queue in this
    // file (cw_ticket_history_sync_queue immediately above is the closest
    // analog).
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cw_opportunity_sync_queue (
            customer_id INTEGER PRIMARY KEY,
            connectwise_id TEXT NOT NULL,
            company_name TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            error_message TEXT,
            queued_at TEXT NOT NULL DEFAULT (datetime('now')),
            processed_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cw_opportunity_sync_queue_status ON cw_opportunity_sync_queue(status)');

    // Asset Assignments: per-contact "inactive" flag, mirroring the Account Contacts inactive
    // control (app.js's contacts-toggle-inactive) but scoped to this screen's own IT Glue
    // contact ids -- a different identity space than the ConnectWise-synced `contacts` table
    // (IT Glue and ConnectWise contacts are separately synced and not reliably matchable by id
    // or even email), so this is its own flag rather than trying to join the two. Added
    // 2026-10-15 per Michael.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS asset_contact_status (
            customer_id INTEGER NOT NULL,
            contact_id INTEGER NOT NULL,
            contact_name TEXT NOT NULL DEFAULT '',
            inactive INTEGER NOT NULL DEFAULT 0,
            set_by_name TEXT NOT NULL DEFAULT '',
            set_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (customer_id, contact_id)
        )
    SQL);

    // Asset Assignments grid: a manual value for one (contact, column) cell -- e.g. the
    // Microsoft License a rep picked for someone during a meeting, or a Firewall/VPN/DUO
    // assignment IT Glue doesn't track at all. IT Glue's own API is read-only here (see
    // itglue.php's file header), so this is the record of what was DECIDED, not a live push
    // back to IT Glue/Microsoft -- the matching to-do (see relationships_itglue_create_todo() /
    // the override_set action, both in itglue.php) is what drives the actual follow-through.
    // Latest value per cell only; the to-do created alongside each change is the history.
    // Added 2026-10-15 per Michael.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS asset_overrides (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL,
            contact_id INTEGER NOT NULL,
            column_key TEXT NOT NULL,
            value TEXT NOT NULL DEFAULT '',
            set_by_name TEXT NOT NULL DEFAULT '',
            set_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE (customer_id, contact_id, column_key)
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_asset_overrides_customer ON asset_overrides(customer_id)');

    // Asset Assignments grid: the manual (non-IT-Glue-backed) columns every rep sees, the same
    // across every customer -- "configurable like a spreadsheet" (Michael, 2026-10-15) means the
    // team can add/remove a column here, not that each customer gets its own layout. Computer /
    // Microsoft License / Software are built into assets.js itself (they're backed by real IT
    // Glue joins); this table is only the extra manual columns layered on top of those. options
    // is a comma-separated preset list shown in the cell's dropdown (NULL = free text).
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS asset_grid_columns (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            column_key TEXT NOT NULL UNIQUE,
            label TEXT NOT NULL,
            options TEXT,
            position INTEGER NOT NULL DEFAULT 0,
            created_by_name TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    $seedAssetColumn = static function (string $key, string $label, string $options, int $pos) use ($pdo): void {
        $stmt = $pdo->prepare('INSERT OR IGNORE INTO asset_grid_columns (column_key, label, options, position, created_by_name) VALUES (:k, :l, :o, :p, :by)');
        $stmt->execute([':k' => $key, ':l' => $label, ':o' => $options, ':p' => $pos, ':by' => 'system']);
    };
    $seedAssetColumn('firewall', 'Firewall Assignment', 'Managed, Customer-owned, None', 10);
    $seedAssetColumn('vpn', 'VPN Assignment', 'Enabled, Not enabled', 11);
    $seedAssetColumn('duo', 'DUO', 'Enrolled, Not enrolled', 12);
    $seedAssetColumn('guardz', 'Guardz', 'Protected, Not protected', 13);

    // Project Relationship Coordinator assignment email -- added
    // 2026-11-11 per Michael: assigning a coordinator to a project
    // (project_assignments above) should send that coordinator an email
    // from Solutions Hub announcing them as the project's "Project
    // Relationship Coordinator" and spelling out their responsibility
    // (see relationships/api/project-assignment-email.php). Same
    // fail-open pattern as meeting_tasks.email_status/email_error -- a
    // send failure never blocks or undoes the assignment itself, it's
    // only recorded here for troubleshooting.
    relationships_add_column_if_missing($pdo, 'project_assignments', 'email_status', 'TEXT');
    relationships_add_column_if_missing($pdo, 'project_assignments', 'email_error', 'TEXT');

    // Outlook add-in ("Send to Relationships") -- added 2026-11-12 per
    // Michael: a rep viewing an email in Outlook can create a Meeting or
    // a To-Do from it, with the email itself auto-filed as a Document
    // (see relationships/api/outlook-addin.php and
    // claude/relationships-outlook-addin-plan.md).
    //
    // meeting_time/source_email_document_id: Create-a-Meeting lets the
    // rep set a time, not just a date (nothing in this table has ever
    // carried a time before), and auto-attaches the email that spawned
    // it as a Document -- optional/nullable so the existing web app's
    // own meeting-creation form (which collects neither) is completely
    // unaffected; it just keeps leaving both null, exactly as before.
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'meeting_time', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'source_email_document_id', 'INTEGER REFERENCES customer_documents(id)');

    // attached_document_id: Create-a-To-Do attaches the spawning email to
    // that SPECIFIC to-do (not just the customer in general) -- nothing
    // in meeting_tasks has ever linked to a Document before. Optional/
    // nullable; every to-do created the normal way (web app) just leaves
    // it null.
    relationships_add_column_if_missing($pdo, 'meeting_tasks', 'attached_document_id', 'INTEGER REFERENCES customer_documents(id)');

    // Bearer tokens for the add-in's task pane -- it runs in Outlook's own
    // sandboxed webview, which does not reliably share this site's session
    // cookie, so a rep signs in once per device via a small OAuth-dialog
    // flow (auth/addin-login.php + auth/addin-callback.php) that mints one
    // of these instead of setting the session cookie. Only the SHA-256
    // hash is ever stored -- the raw token is handed back to the task pane
    // exactly once, over the dialog's own message channel, and never
    // logged or re-displayed. last_used_at is bumped on every authed call
    // (relationships_require_login_or_bearer() in _util.php) so a stale/
    // abandoned token is easy to spot; revoked_at lets a token be killed
    // without deleting the audit row.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS addin_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            crc_user_id INTEGER NOT NULL REFERENCES crc_users(id),
            email TEXT NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            last_used_at TEXT,
            revoked_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_addin_tokens_user ON addin_tokens(crc_user_id)');

    // "Email To-Dos" -- the Create-a-To-Do path still needs a parent
    // customer_meetings row (meeting_tasks.meeting_id stays NOT NULL;
    // loosening that would touch the meetings UI, the per-coordinator
    // calendar, and the global dashboard). Rather than a real table, this
    // is just a marker: email_todos_meeting_id on customers records which
    // ONE auto-created "Email To-Dos" meeting (if any) this customer's
    // add-in-originated to-dos reuse, so a second email never creates a
    // second placeholder meeting for the same customer. Invisible
    // plumbing -- the rep chose "Create a To-Do," not "Create a Meeting,"
    // and the UI never surfaces this row directly.
    relationships_add_column_if_missing($pdo, 'customers', 'email_todos_meeting_id', 'INTEGER REFERENCES customer_meetings(id)');

    // Meeting invites -- added 2026-11-30, per Michael: a Hub meeting is
    // now a real Outlook appointment (subject, body, schedule, invitees),
    // organized by the signed-in rep and synced to THEIR calendar. See
    // meeting-invites.php. All additive/nullable, so every existing meeting
    // (and the Outlook add-in's Create-a-Meeting, which sends no invite)
    // keeps working untouched.
    //   meeting_end_time        -- end clock time "HH:MM" (meeting_time, added
    //                              2026-11-12, is the START).
    //   outlook_event_id        -- Graph event id on the organizer's calendar.
    //   outlook_organizer_email -- WHOSE calendar holds it; edits/cancels go
    //                              there even if a different rep clicks Edit.
    //   outlook_status/error    -- 'pushed'|'error'|'skipped'|'cancelled' and
    //                              the Graph message, same shape as cw_push_*.
    //   cancelled_at/by         -- set by the Cancel Meeting action. A
    //                              cancelled meeting stays visible (history)
    //                              but no longer counts as a meeting "set"
    //                              on the front-page weekly gauge.
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'meeting_end_time', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'outlook_event_id', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'outlook_organizer_email', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'outlook_status', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'outlook_error', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'cancelled_at', 'TEXT');
    relationships_add_column_if_missing($pdo, 'customer_meetings', 'cancelled_by_name', 'TEXT');

    // Invitees -- CodeBlue staff and outside contacts alike, free-typed by
    // email (is_internal is derived from the @codebluetechnology.com domain
    // at save time, purely for display grouping). Replaced wholesale on
    // every create/edit rather than diffed.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS meeting_attendees (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            meeting_id INTEGER NOT NULL REFERENCES customer_meetings(id) ON DELETE CASCADE,
            email TEXT NOT NULL,
            name TEXT,
            is_internal INTEGER NOT NULL DEFAULT 0
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_meeting_attendees_meeting ON meeting_attendees(meeting_id)');

    // Sherweb (Cumulus) Microsoft 365 renewals -- added 2026-12-04, per
    // Michael. See sherweb-core.php for the whole design. Synced data, not
    // source: rebuilt by the nightly sync (sherweb-cron.php) or an admin's
    // "Sync now", except sherweb_customer_links, which holds the manual
    // "this Sherweb account is this client" pins and survives every sync.
    //   sherweb_customers.customer_id  -- the matched Relationships customer
    //                                     (NULL = unmatched / ignored).
    //   sherweb_customers.match_method -- 'manual' | 'name' | 'contains' |
    //                                     'ignored' | '' (no match).
    //   sherweb_customers.queued       -- 1 while a sync still has to fetch
    //                                     this account's subscriptions.
    //   sherweb_subscriptions.term_end_date -- last day of the commitment
    //                                     term ("YYYY-MM-DD"); auto_renew 0 =
    //                                     will not renew (cancelling), NULL =
    //                                     no commitment term at all.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS sherweb_customers (
            sherweb_id TEXT PRIMARY KEY,
            display_name TEXT NOT NULL DEFAULT '',
            path_json TEXT,
            suspended_on TEXT,
            city TEXT,
            region TEXT,
            customer_id INTEGER REFERENCES customers(id) ON DELETE SET NULL,
            match_method TEXT NOT NULL DEFAULT '',
            queued INTEGER NOT NULL DEFAULT 0,
            seen_at TEXT,
            synced_at TEXT,
            sync_error TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sherweb_customers_customer ON sherweb_customers(customer_id)');
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS sherweb_subscriptions (
            id TEXT PRIMARY KEY,
            sherweb_customer_id TEXT NOT NULL,
            product_name TEXT NOT NULL DEFAULT '',
            description TEXT NOT NULL DEFAULT '',
            sku TEXT NOT NULL DEFAULT '',
            quantity INTEGER NOT NULL DEFAULT 0,
            purchase_date TEXT,
            term_type TEXT,
            term_end_date TEXT,
            auto_renew INTEGER,
            renewal_date TEXT,
            scheduled_quantity INTEGER,
            renew_to_est INTEGER NOT NULL DEFAULT 0,
            est_status TEXT NOT NULL DEFAULT '',
            vendor_name TEXT NOT NULL DEFAULT '',
            is_microsoft INTEGER NOT NULL DEFAULT 0,
            synced_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sherweb_subscriptions_customer ON sherweb_subscriptions(sherweb_customer_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sherweb_subscriptions_term_end ON sherweb_subscriptions(term_end_date)');
    // Provided Licenses (Solutions Hub > IT Services) -- added 2026-12-07 per Michael: the Sherweb
    // catalog with its prices, synced by sherweb-catalog-core.php and quoted from the Hub. One row per
    // Sherweb SKU; each sync replaces the whole table. recurring_fee/setup_fee are exactly what Sherweb's
    // pricing call returns for the catalog customer (CodeBlue's Cumulus price list), per billing_cycle
    // ('monthly' | 'yearly' | 'once'). cost is only filled when Sherweb's catalog itself carries one.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS sherweb_catalog_items (
            sku TEXT PRIMARY KEY,
            name TEXT NOT NULL DEFAULT '',
            description TEXT NOT NULL DEFAULT '',
            vendor TEXT NOT NULL DEFAULT '',
            category TEXT NOT NULL DEFAULT '',
            term TEXT NOT NULL DEFAULT '',
            billing_cycle TEXT NOT NULL DEFAULT '',
            recurring_fee REAL,
            setup_fee REAL,
            currency TEXT NOT NULL DEFAULT '',
            cost REAL,
            is_microsoft INTEGER NOT NULL DEFAULT 0,
            priced INTEGER NOT NULL DEFAULT 0,
            raw_json TEXT,
            synced_at TEXT
        )
    SQL);
    // segment (added 2026-12-07 after the first live sync): Commercial | Non-profit | Education | Government,
    // read from the product name -- Microsoft prices the same product per segment.
    relationships_add_column_if_missing($pdo, 'sherweb_catalog_items', 'segment', "TEXT NOT NULL DEFAULT ''");
    // Every active CodeBlue ConnectWise member (cw-members-core.php) -- added 2026-12-07 so the Outlook
    // add-in's To-Do "Assigned to" list offers every employee with a ConnectWise login, not just the
    // fixed 7-name roster. A cache of /system/members, replaced on each refresh.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cw_members (
            cw_member_id INTEGER PRIMARY KEY,
            identifier TEXT NOT NULL DEFAULT '',
            name TEXT NOT NULL,
            email TEXT NOT NULL DEFAULT '',
            synced_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cw_members_name ON cw_members(name)');
    // Each rep's starred Provided Licenses (sherweb-catalog.php?action=favorite), pinned to the top of
    // their list -- added 2026-12-07. Keyed by SKU, not a foreign key: a starred SKU Sherweb drops just
    // stops showing, and comes back if Sherweb lists it again.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS sherweb_license_favorites (
            user_id INTEGER NOT NULL REFERENCES crc_users(id) ON DELETE CASCADE,
            sku TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (user_id, sku)
        )
    SQL);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS sherweb_customer_links (
            sherweb_id TEXT PRIMARY KEY,
            customer_id INTEGER REFERENCES customers(id) ON DELETE CASCADE,
            linked_by TEXT NOT NULL DEFAULT '',
            linked_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);
    // Daily Digest email (myday/api/daily-digest-*.php) -- added 2026-12-17 per Michael. One row per
    // recipient per day; status 'sent' blocks a second send the same day (a re-run of the cron only
    // retries the ones that failed). kind = 'rep' | 'oversight'.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS daily_digest_log (
            digest_date TEXT NOT NULL,
            recipient_email TEXT NOT NULL,
            recipient_name TEXT NOT NULL DEFAULT '',
            kind TEXT NOT NULL DEFAULT 'rep',
            status TEXT NOT NULL,
            error TEXT,
            subject TEXT,
            sent_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (digest_date, recipient_email)
        )
    SQL);
    // "Add to Outlook" on a to-do (todo-calendar-core.php) -- added 2026-12-17 per Michael. One row per
    // to-do per rep: the Outlook event it made on that rep's own calendar, so adding it again moves the
    // event instead of making a second one. source = 'general' (general_todos) | 'meeting' (meeting_tasks).
    // start_local/end_local are Eastern wall-clock "YYYY-MM-DDTHH:MM:SS".
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS todo_calendar_events (
            source TEXT NOT NULL,
            todo_id INTEGER NOT NULL,
            user_email TEXT NOT NULL,
            event_id TEXT NOT NULL,
            start_local TEXT NOT NULL,
            end_local TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (source, todo_id, user_email)
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_todo_calendar_events_user ON todo_calendar_events(user_email)');
}

/**
 * SQLite has no "ADD COLUMN IF NOT EXISTS" -- check PRAGMA table_info first
 * so re-running migrate() on a database that already has the column (every
 * request after the first deploy of a schema change) is a no-op instead of
 * an error.
 */
function relationships_add_column_if_missing(PDO $pdo, string $table, string $column, string $type): void
{
    $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
        if ($col['name'] === $column) {
            return;
        }
    }
    $pdo->exec("ALTER TABLE $table ADD COLUMN $column $type");
}

function relationships_seed_mock_data(PDO $pdo): void
{
    $catalog = relationships_catalog();

    $insertCustomer = $pdo->prepare(
        'INSERT INTO customers (connectwise_id, name, is_mock, is_peoplefirst, voip_hosted_elsewhere, voip_hosted_agreement_name, is_prospect_only)
         VALUES (:cw, :name, 1, :pf, :hv, :hvname, :prospect)'
    );
    $insertService = $pdo->prepare(
        'INSERT INTO customer_services (customer_id, pillar_id, pillar_name, service_id, service_name, product_label, qty, unit, source)
         VALUES (:customer_id, :pillar_id, :pillar_name, :service_id, :service_name, :product_label, :qty, :unit, \'mock\')'
    );

    $addService = function (int $customerId, string $pillarId, string $serviceId, string $productLabel, float $qty, ?string $unit) use ($insertService, $catalog): void {
        $insertService->execute([
            ':customer_id' => $customerId,
            ':pillar_id' => $pillarId,
            ':pillar_name' => $catalog[$pillarId]['name'],
            ':service_id' => $serviceId,
            ':service_name' => $catalog[$pillarId]['services'][$serviceId],
            ':product_label' => $productLabel,
            ':qty' => $qty,
            ':unit' => $unit,
        ]);
    };

    // A handful of realistic sample customers with deliberately varied
    // service mixes, so every part of the dashboard (bright pillars, dark
    // pillars, drill-down quantities, an empty-roster edge case) has
    // something real to show against.

    $insertCustomer->execute([':cw' => 'MOCK-1001', ':name' => 'Riverbend Family Dental', ':pf' => 1, ':hv' => 0, ':hvname' => null, ':prospect' => 0]);
    $c1 = (int) $pdo->lastInsertId();
    $addService($c1, 'it', 'managed-it', 'PeopleFirst Managed IT — Per Person', 12, 'people');
    $addService($c1, 'it', 'cyber-security', 'SentinelOne EDR', 18, 'per workstation');
    $addService($c1, 'it', 'cyber-security', 'Guardz', 18, 'per workstation');
    $addService($c1, 'it', 'provided-equipment', 'Provided Firewall — CBT145', 1, 'device');
    // No Data Center, VoIP, Cabling, or Premise Security — good "mostly dark"
    // example. PeopleFirst top-tier member (is_peoplefirst) — good example
    // for the gold search/header highlight even with a mostly-dark pillar grid.

    $insertCustomer->execute([':cw' => 'MOCK-1002', ':name' => 'Blue Ridge Manufacturing', ':pf' => 0, ':hv' => 0, ':hvname' => null, ':prospect' => 0]);
    $c2 = (int) $pdo->lastInsertId();
    $addService($c2, 'it', 'managed-it', 'PeopleFirst Managed IT — Per Person', 64, 'people');
    $addService($c2, 'it', 'cyber-security', 'SentinelOne EDR', 71, 'per workstation');
    $addService($c2, 'it', 'cyber-security', 'Managed Patch Management', 71, 'per workstation');
    $addService($c2, 'it', 'provided-equipment', 'Provided Firewall — CBM390', 2, 'device');
    $addService($c2, 'dc', 'private-cloud', 'Private Cloud Hosting', 1, 'environment');
    $addService($c2, 'dc', 'disaster-recovery', 'Failover and Disaster Recovery', 1, 'plan');
    $addService($c2, 'voip', 'cloud-voice', 'Cloud Voice System', 64, 'seats');
    $addService($c2, 'cabling', 'cabling-business', 'Data Cabling for Business', 1, 'site');
    // No Premise Security — a good single-pillar-missing example.

    $insertCustomer->execute([
        ':cw' => 'MOCK-1003', ':name' => 'Commonwealth Title & Escrow', ':pf' => 0,
        ':hv' => 1, ':hvname' => 'Voice Agreement - Zultys Hosted', ':prospect' => 0,
    ]);
    $c3 = (int) $pdo->lastInsertId();
    $addService($c3, 'it', 'help-desk', 'Help Desk Support', 22, 'people');
    $addService($c3, 'security', 'ip-cameras', 'IP Camera System — 8 cameras', 8, 'cameras');
    $addService($c3, 'security', 'access-control', 'Access Control System', 4, 'doors');
    // IT only has Help Desk (no Cyber Security, no Managed IT) — good
    // partial-pillar example (pillar shows bright, but roster inside still
    // lists the missing IT services). Also this build's example of a
    // manufacturer-hosted voice platform (voip_hosted_elsewhere) — an
    // empty ConnectWise Voice Agreement, no VoIP cross-sell should be
    // suggested for it even though the VoIP pillar shows no active
    // CodeBlue-sold services.

    $insertCustomer->execute([':cw' => 'MOCK-1004', ':name' => 'Tidewater Logistics Group', ':pf' => 0, ':hv' => 0, ':hvname' => null, ':prospect' => 0]);
    $c4 = (int) $pdo->lastInsertId();
    $addService($c4, 'it', 'managed-it', 'PeopleFirst Managed IT — Per Person', 140, 'people');
    $addService($c4, 'it', 'cyber-security', 'SentinelOne EDR', 155, 'per workstation');
    $addService($c4, 'it', 'cyber-security', 'Guardz', 155, 'per workstation');
    $addService($c4, 'it', 'cyber-security', 'Managed Patch Management', 155, 'per workstation');
    $addService($c4, 'it', 'provided-equipment', 'Provided Firewall — CBM590 (Advanced Security)', 3, 'device');
    $addService($c4, 'it', 'equipment-sales', 'New Workstation Purchase', 12, 'units');
    $addService($c4, 'dc', 'private-cloud', 'Private Cloud Hosting', 1, 'environment');
    $addService($c4, 'dc', 'public-cloud', 'Microsoft Azure Management', 1, 'tenant');
    $addService($c4, 'dc', 'internet-sourcing', 'Internet Connectivity Sourcing', 3, 'circuits');
    $addService($c4, 'dc', 'hardware-hosting', 'Hardware Hosting', 1, 'rack');
    $addService($c4, 'dc', 'disaster-recovery', 'Failover and Disaster Recovery', 1, 'plan');
    $addService($c4, 'voip', 'cloud-voice', 'Cloud Voice System', 140, 'seats');
    $addService($c4, 'voip', 'call-center', 'Call Center', 12, 'agents');
    $addService($c4, 'voip', 'conference-room', 'Conference Room Solutions', 4, 'rooms');
    $addService($c4, 'cabling', 'cabling-business', 'Data Cabling for Business', 1, 'site');
    $addService($c4, 'cabling', 'data-closet', 'Data Closet Installation', 2, 'closets');
    $addService($c4, 'security', 'ip-cameras', 'IP Camera System — 24 cameras', 24, 'cameras');
    $addService($c4, 'security', 'access-control', 'Access Control System', 18, 'doors');
    // Every pillar lit up — good "fully engaged, nothing to cross-sell at
    // the pillar level" example (roster inside each pillar can still show
    // a missing service or two).

    $insertCustomer->execute([':cw' => 'MOCK-1005', ':name' => 'Piedmont Veterinary Partners', ':pf' => 0, ':hv' => 0, ':hvname' => null, ':prospect' => 0]);
    $c5 = (int) $pdo->lastInsertId();
    // Zero active services -- good empty-state example (every pillar dark).
    // NOT flagged is_prospect_only -- this one's just an ordinary customer
    // who happens to have nothing synced yet, distinct from the dedicated
    // Prospect example below.

    $insertCustomer->execute([':cw' => 'MOCK-1006', ':name' => 'Harborview Consulting Group', ':pf' => 0, ':hv' => 0, ':hvname' => null, ':prospect' => 1]);
    $c6 = (int) $pdo->lastInsertId();
    // Zero active services AND is_prospect_only -- CodeBlue's Prospect sync
    // example (connectwise-prospect-sync-core.php): a real ConnectWise
    // Company with no agreement of any kind, badged distinctly from an
    // ordinary customer with nothing synced (Piedmont above) so a CRC can
    // tell "cold/warm lead" apart from "existing customer, just nothing
    // recorded here yet."
}

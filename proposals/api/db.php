<?php
declare(strict_types=1);

/**
 * proposals/api/db.php
 *
 * SQLite store for Proposal Creator (added 2026-12-11, per Michael: turn the
 * bland part-number/price quotes that come out of ConnectWise Sell into
 * branded customer proposals with value statements, product pictures and a
 * program explanation, built from whatever context the rep has -- Sell
 * exports, spreadsheets, PDFs, Word documents, pasted notes and web links).
 *
 * Same self-contained pattern as marketing/api/db.php: its own database
 * under proposals/data/ (data/.htaccess denies all direct HTTP access),
 * identity from the shared Microsoft 365 session (auth/session.php), and
 * "who did this" stored as name/email strings rather than a user id.
 *
 * Tables:
 *   proposals  one row per proposal. `type` is 'custom' (Custom Solution)
 *              or 'peoplefirst' (PeopleFirst Solution) -- the two looks
 *              Michael asked for. `prefs_json` holds the rep's formatting /
 *              export choices, `rep_prompt` their free-text direction, and
 *              `content_json` the generated proposal (see generate-core.php
 *              for its shape). `status` is draft | generating | ready |
 *              error; generation runs in the background and the page polls.
 *              `version` increments on every save so two tabs can't
 *              silently overwrite each other (409 on a stale save).
 *   sources    the context the rep supplied: an uploaded file, pasted
 *              text, or a web link. Text is extracted once at upload time
 *              (sources-core.php) and kept in `extracted_text`; PDFs are
 *              kept on disk and handed to the model as documents instead.
 *   images     product pictures: uploaded images, pictures pulled out of a
 *              Word document, or pictures found on a linked product page.
 *              Bytes live at data/images/<id>.<ext>, served only through
 *              api/images.php after the sign-in check.
 *   revisions  a snapshot of content_json each time the AI writes or
 *              rewrites a proposal, so a rep can step back after a refine.
 */

function proposals_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $dataDir = proposals_data_dir();
    if (!is_dir($dataDir)) {
        mkdir($dataDir, 0770, true);
    }
    $pdo = new PDO('sqlite:' . $dataDir . '/proposals.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 8000');

    proposals_migrate($pdo);
    return $pdo;
}

function proposals_data_dir(): string
{
    return __DIR__ . '/../data';
}

function proposals_migrate(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS proposals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL DEFAULT '',
            type TEXT NOT NULL DEFAULT 'custom',
            customer_name TEXT NOT NULL DEFAULT '',
            contact_name TEXT NOT NULL DEFAULT '',
            contact_title TEXT NOT NULL DEFAULT '',
            sell_quote_number TEXT NOT NULL DEFAULT '',
            rep_prompt TEXT NOT NULL DEFAULT '',
            prefs_json TEXT NOT NULL DEFAULT '{}',
            content_json TEXT,
            status TEXT NOT NULL DEFAULT 'draft',
            job_error TEXT,
            job_started_at TEXT,
            job_instruction TEXT,
            generated_at TEXT,
            tokens_in INTEGER NOT NULL DEFAULT 0,
            tokens_out INTEGER NOT NULL DEFAULT 0,
            version INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            created_by_name TEXT NOT NULL DEFAULT '',
            created_by_email TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL,
            updated_by_name TEXT NOT NULL DEFAULT '',
            deleted_at TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_prop_updated ON proposals(deleted_at, updated_at);
        CREATE INDEX IF NOT EXISTS idx_prop_owner ON proposals(created_by_email, updated_at);

        CREATE TABLE IF NOT EXISTS sources (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            proposal_id INTEGER NOT NULL REFERENCES proposals(id) ON DELETE CASCADE,
            kind TEXT NOT NULL,                -- file | paste | link
            label TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '',
            original_filename TEXT NOT NULL DEFAULT '',
            ext TEXT NOT NULL DEFAULT '',
            size_bytes INTEGER NOT NULL DEFAULT 0,
            extracted_text TEXT NOT NULL DEFAULT '',
            send_as_document INTEGER NOT NULL DEFAULT 0,  -- 1 = PDF handed to the model as-is
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            created_by_name TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_prop_sources ON sources(proposal_id);

        CREATE TABLE IF NOT EXISTS images (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            proposal_id INTEGER NOT NULL REFERENCES proposals(id) ON DELETE CASCADE,
            source_id INTEGER REFERENCES sources(id) ON DELETE SET NULL,
            origin TEXT NOT NULL,              -- upload | document | link
            caption TEXT NOT NULL DEFAULT '',
            ext TEXT NOT NULL,
            mime TEXT NOT NULL,
            width INTEGER NOT NULL DEFAULT 0,
            height INTEGER NOT NULL DEFAULT 0,
            size_bytes INTEGER NOT NULL DEFAULT 0,
            source_url TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_prop_images ON images(proposal_id);

        CREATE TABLE IF NOT EXISTS revisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            proposal_id INTEGER NOT NULL REFERENCES proposals(id) ON DELETE CASCADE,
            content_json TEXT NOT NULL,
            instruction TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            created_by_name TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_prop_revisions ON revisions(proposal_id, id);
    SQL);
}

function proposals_now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

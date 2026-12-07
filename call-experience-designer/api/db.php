<?php
/**
 * call-experience-designer/api/db.php
 *
 * Opens (and, on first run, creates) the Call In Experience Designer
 * app's SQLite database. Self-contained sub-app, same pattern as
 * ratesheet/api/db.php: its own accounts table (rep logins, via the
 * shared Microsoft 365 SSO -- see auth/session.php) and its own tables
 * for every "Call In Experience" request a rep sends out plus the four
 * recorded/uploaded tracks a customer submits against it.
 *
 * Added 2026-10-23 per Michael's request: a rep sends a customer a
 * tokenized link to a public recording page (record.html); the customer
 * records or uploads up to four fixed phone-system greeting tracks (Main
 * System Greeting, Phone Tree Menu, General Holiday Message, Emergency
 * Message), each with an optional date-start/date-stop window, types
 * their Company Name, and submits. service@codebluetechnology.com gets
 * an email with a link to the authenticated rep-side record (receipt.html)
 * to play/download each track -- see api/public.php's header for why that
 * link is login-gated rather than a second public token.
 *
 * Unlike ratesheet/, this app never talks to ConnectWise or any other
 * third-party API -- it's purely a recording/upload + email workflow, so
 * there's no connectwise-config.php or similar to .gitignore.
 *
 * The database file lives in call-experience-designer/data/, which is:
 *   - listed in this folder's own .gitignore (runtime data, not source --
 *     a `git pull` deploy must never overwrite or wipe it)
 *   - blocked from direct HTTP access by data/.htaccess (same "Deny from
 *     all" treatment as ratesheet/data/, register/data/, relationships/data/)
 *
 * Every other call-experience-designer/api/*.php file starts with:
 *   require __DIR__ . '/db.php';
 *   $pdo = call_experience_db();
 */

declare(strict_types=1);

function call_experience_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $dataDir = __DIR__ . '/../data';
    if (!is_dir($dataDir)) {
        mkdir($dataDir, 0770, true);
    }
    $dbPath = $dataDir . '/call-experience.sqlite';

    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');

    call_experience_migrate($pdo);

    return $pdo;
}

function call_experience_migrate(PDO $pdo): void
{
    // password_hash is a required-but-unused column, same reasoning as
    // ratesheet_users/register_users/crc_users: auth/local-user.php's
    // auth_upsert_local_user() writes a random placeholder into it on
    // first sign-in (real auth is the shared Microsoft 365 session, not a
    // local password).
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS call_experience_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    SQL);

    // One row per "Call In Experience" link a rep sends. Created at
    // send-time with just the rep + customer email + a random token;
    // company_name/submitted_at are filled in by public.php's
    // ?action=submit. Nothing here is ever deleted.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS call_experience_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token TEXT NOT NULL UNIQUE,

            created_by_user_id INTEGER REFERENCES call_experience_users(id),
            rep_name TEXT NOT NULL,
            rep_email TEXT NOT NULL,

            customer_email TEXT NOT NULL,
            company_name TEXT,

            -- 'pending' (link sent, customer hasn't submitted yet) |
            -- 'submitted' (customer clicked Submit -- tracks/dates are
            -- locked from further editing on the public page from this
            -- point on, same "already submitted" convention ratesheet
            -- uses).
            status TEXT NOT NULL DEFAULT 'pending',

            notify_email_status TEXT,  -- service@ notice: 'sent' | 'failed' | NULL (not yet attempted)
            ip_address TEXT,           -- submitting IP, same audit-trail convention as ratesheet

            sent_at TEXT NOT NULL DEFAULT (datetime('now')),
            submitted_at TEXT
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_call_experience_requests_status ON call_experience_requests(status)');

    // One row per track per request -- at most 4 (track_key is one of the
    // 4 fixed keys below), created/updated as the customer records,
    // uploads, or clears each one, and as date_start/date_stop are set.
    // A row can exist with dates set but no file yet (dates are saved
    // independently of a recording/upload, per the public page's
    // behavior), or a file with no dates (both are optional, per
    // Michael's "both fields are not required but available").
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS call_experience_tracks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            request_id INTEGER NOT NULL REFERENCES call_experience_requests(id) ON DELETE CASCADE,
            track_key TEXT NOT NULL,   -- 'main_greeting' | 'phone_tree' | 'general_holiday' | 'emergency' | 'dept_<hex>' (department message, 2026-12-07)

            date_start TEXT,          -- 'YYYY-MM-DD' or NULL
            time_start TEXT,          -- 'HH:MM' (24-hour, from <input type="time">) or NULL -- added 2026-10-27 per Michael: the start/stop window needs an hour/minute (AM/PM-displayed) component, not just a date
            date_stop TEXT,           -- 'YYYY-MM-DD' or NULL
            time_stop TEXT,           -- 'HH:MM' (24-hour) or NULL -- same as time_start above

            stored_filename TEXT,     -- e.g. 'main_greeting.wav', relative to call_experience_track_dir($requestId) -- NULL when no file yet (cleared, or never recorded)
            original_filename TEXT,   -- customer's own filename, for an uploaded (not recorded) track
            source TEXT,              -- 'recorded' | 'uploaded' | NULL (no file)
            size_bytes INTEGER,
            uploaded_at TEXT,

            updated_at TEXT NOT NULL DEFAULT (datetime('now')),

            UNIQUE (request_id, track_key)
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_call_experience_tracks_request ON call_experience_tracks(request_id)');

    // Live-upgrade path for a database file that already exists from
    // before 2026-10-27 (time_start/time_stop didn't exist yet) -- the
    // CREATE TABLE IF NOT EXISTS above only applies to a brand-new
    // database, so an already-deployed one needs these added here.
    call_experience_add_column_if_missing($pdo, 'call_experience_tracks', 'time_start', 'TEXT');
    call_experience_add_column_if_missing($pdo, 'call_experience_tracks', 'time_stop', 'TEXT');

    // Added 2026-12-07 per Michael:
    //   - Department messages: under the Main System Greeting the customer can add any number of
    //     extra audio files, one per department, each with a title they type ("Sales", "Billing").
    //     These are rows with track_key 'dept_<hex>' (see call_experience_is_department_key()),
    //     title set, and sort_order giving their order. The title is also the downloaded file name.
    //   - Every track (the 4 fixed ones and departments) can carry an optional extension and free-text
    //     notes ("instructions for the tech"), which go into the email to service@.
    call_experience_add_column_if_missing($pdo, 'call_experience_tracks', 'title', 'TEXT');
    call_experience_add_column_if_missing($pdo, 'call_experience_tracks', 'extension', 'TEXT');
    call_experience_add_column_if_missing($pdo, 'call_experience_tracks', 'notes', 'TEXT');
    call_experience_add_column_if_missing($pdo, 'call_experience_tracks', 'sort_order', 'INTEGER NOT NULL DEFAULT 0');
}

/** True for a customer-added department message key ('dept_' + 8-16 hex chars). */
function call_experience_is_department_key(string $key): bool
{
    return preg_match('/^dept_[a-f0-9]{8,16}$/', $key) === 1;
}

/** At most this many department messages per request -- a sanity cap, not a business rule. */
const CALL_EXPERIENCE_MAX_DEPARTMENTS = 40;

/**
 * Every track for one request, in display order: Main System Greeting, then the department
 * messages (sort_order), then the other 3 fixed tracks. Fixed tracks with no row yet come back
 * empty. Shared by public.php (customer page) and requests.php (rep review page) so both always
 * agree. 'kind' is 'fixed' | 'department'; 'label' is the fixed label or the department's title.
 */
function call_experience_all_tracks(PDO $pdo, int $requestId): array
{
    $stmt = $pdo->prepare('SELECT * FROM call_experience_tracks WHERE request_id = :rid ORDER BY sort_order, id');
    $stmt->execute([':rid' => $requestId]);
    $byKey = [];
    $departments = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (call_experience_is_department_key((string) $row['track_key'])) {
            $departments[] = $row;
        } else {
            $byKey[$row['track_key']] = $row;
        }
    }
    $shape = static function (string $key, string $kind, string $label, ?array $row): array {
        return [
            'track_key' => $key,
            'kind' => $kind,
            'label' => $label,
            'title' => $row['title'] ?? null,
            'extension' => $row['extension'] ?? null,
            'notes' => $row['notes'] ?? null,
            'date_start' => $row['date_start'] ?? null,
            'time_start' => $row['time_start'] ?? null,
            'date_stop' => $row['date_stop'] ?? null,
            'time_stop' => $row['time_stop'] ?? null,
            'has_file' => $row !== null && $row['stored_filename'] !== null,
            'source' => $row['source'] ?? null,
            'original_filename' => $row['original_filename'] ?? null,
            'size_bytes' => ($row !== null && $row['size_bytes'] !== null) ? (int) $row['size_bytes'] : null,
            'uploaded_at' => $row['uploaded_at'] ?? null,
        ];
    };
    $out = [];
    foreach (call_experience_track_defs() as $key => $label) {
        $out[] = $shape($key, 'fixed', $label, $byKey[$key] ?? null);
        if ($key === 'main_greeting') {
            foreach ($departments as $d) {
                $title = trim((string) ($d['title'] ?? ''));
                $out[] = $shape((string) $d['track_key'], 'department', $title !== '' ? $title : 'Untitled department', $d);
            }
        }
    }
    return $out;
}

/**
 * The download file name for a track: the department's title (what the customer typed) or the fixed
 * track's label, made safe for a Content-Disposition header and a Windows file name, plus '.wav'.
 */
function call_experience_track_download_name(array $track): string
{
    $base = $track['kind'] === 'department' ? trim((string) ($track['title'] ?? '')) : (string) $track['label'];
    if ($base === '') {
        $base = 'Department message';
    }
    $base = preg_replace('#[\\\\/:*?"<>|\r\n\t]+#', ' ', $base) ?? $base;
    $base = trim(preg_replace('/\s+/', ' ', $base) ?? $base, " .");
    return mb_substr($base !== '' ? $base : 'Department message', 0, 100) . '.wav';
}

/** Same ALTER-TABLE-if-needed helper as register/relationships/ratesheet use for live schema changes. */
function call_experience_add_column_if_missing(PDO $pdo, string $table, string $column, string $definition): void
{
    $stmt = $pdo->query("PRAGMA table_info($table)");
    $existing = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array($column, $existing, true)) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
    }
}

/**
 * The 4 fixed tracks a customer records/uploads, in display order.
 * Single source of truth for key => label -- read by public.php,
 * requests.php, and both front-end JS files keep their own copy in sync
 * (see record.js's TRACKS array).
 *
 * @return array<string,string> track_key => label
 */
function call_experience_track_defs(): array
{
    return [
        'main_greeting' => 'Main System Greeting',
        'phone_tree' => 'Phone Tree Menu',
        'general_holiday' => 'General Holiday Message',
        'emergency' => 'Emergency Message',
    ];
}

/** Where a request's audio files live on disk -- data/.htaccess already blocks direct HTTP access to everything under data/. */
function call_experience_track_dir(int $requestId): string
{
    return __DIR__ . '/../data/tracks/' . $requestId;
}

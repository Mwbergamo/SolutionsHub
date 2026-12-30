<?php
declare(strict_types=1);

/**
 * marketing/api/studio-core.php
 *
 * Storage and brand enforcement for Design Studio (added 2026-12-30, per
 * Michael: "a canva-like experience where CodeBlue employees are allowed to
 * create various sized printable materials ... and pull in approved design
 * elements, verbiage, product descriptions").
 *
 * Lives in the Marketing app's own database (marketing.sqlite) next to the
 * filing cabinet, with its own studio_* tables:
 *   studio_designs   one row per design, or per team template (kind). The
 *                    drawing itself is doc_json; `version` goes up on every
 *                    content save so two people can't silently overwrite each
 *                    other (a stale save gets a 409).
 *   studio_versions  earlier copies of a design, one per 5 minutes of
 *                    editing, newest 30 kept.
 *   studio_library   approved wording and product descriptions. Seeded from
 *                    studio-seed.json; every signed-in employee can add,
 *                    edit or remove entries (Michael, 2026-12-30), and each
 *                    entry records who did it.
 *   studio_assets    uploaded photos and logos. Files live in
 *                    data/studio-assets/ (no direct web access).
 *
 * The brand rule ("Guided": move, resize and rewrite freely, but only
 * approved colors, fonts and logos) is enforced HERE as well as in the
 * editor: studio_clean_doc() rebuilds every saved design from known fields
 * only, so an off-brand color or font can't be stored whatever the page
 * sends. The color and font lists must match marketing/studio/brand.js.
 */

require_once __DIR__ . '/_util.php';

const STUDIO_COLORS = ['#182857', '#799B3E', '#8B2233', '#1A1A1A', '#5B6670', '#C1C6CB', '#E8EBF3', '#EFF3E6', '#F6EAEC', '#F4F6F8', '#FFFFFF'];
// The first release's colors (2026-12-30, morning) and what replaced them. Designs saved then are converted as they're read.
const STUDIO_OLD_COLORS = [
    '#1F3243' => '#182857', '#225789' => '#182857', '#434F81' => '#182857', '#77A131' => '#799B3E', '#E0A63B' => '#799B3E',
    '#EAF1F7' => '#E8EBF3', '#EDF1E3' => '#EFF3E6',
];
const STUDIO_FONTS = ['display', 'heading', 'body'];
const STUDIO_GRAPHICS = ['bands-cover', 'bands-corner', 'corner-tri', 'bands-footer', 'bands-slash', 'rule', 'swoosh', 'squares', 'dots', 'pulse', 'badge'];
const STUDIO_MAX_PAGES = 60;
const STUDIO_MAX_ELEMENTS = 250;
const STUDIO_MAX_DOC_BYTES = 4 * 1024 * 1024;
const STUDIO_ASSET_MAX_BYTES = 25 * 1024 * 1024;
const STUDIO_KEEP_VERSIONS = 30;

function studio_db(): PDO
{
    static $ready = false;
    $pdo = marketing_db();
    if ($ready) {
        return $pdo;
    }
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS studio_designs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL DEFAULT 'design',
            title TEXT NOT NULL,
            format TEXT NOT NULL DEFAULT 'custom',
            doc_json TEXT NOT NULL,
            thumb TEXT NOT NULL DEFAULT '',
            version INTEGER NOT NULL DEFAULT 1,
            page_count INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            created_by_name TEXT NOT NULL DEFAULT '',
            created_by_email TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL,
            updated_by_name TEXT NOT NULL DEFAULT '',
            deleted_at TEXT,
            deleted_by_name TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_studio_designs_kind ON studio_designs(kind, deleted_at, updated_at);
        CREATE TABLE IF NOT EXISTS studio_versions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            design_id INTEGER NOT NULL REFERENCES studio_designs(id) ON DELETE CASCADE,
            doc_json TEXT NOT NULL,
            saved_at TEXT NOT NULL,
            saved_by_name TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_studio_versions_design ON studio_versions(design_id, id);
        CREATE TABLE IF NOT EXISTS studio_library (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            seed_key TEXT UNIQUE,
            type TEXT NOT NULL,
            pillar TEXT NOT NULL DEFAULT 'general',
            title TEXT NOT NULL,
            short TEXT NOT NULL DEFAULT '',
            body TEXT NOT NULL DEFAULT '',
            bullets TEXT NOT NULL DEFAULT '[]',
            updated_at TEXT NOT NULL,
            updated_by_name TEXT NOT NULL DEFAULT '',
            deleted_at TEXT
        );
        CREATE TABLE IF NOT EXISTS studio_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category TEXT NOT NULL DEFAULT 'photo',
            name TEXT NOT NULL,
            ext TEXT NOT NULL,
            width INTEGER NOT NULL,
            height INTEGER NOT NULL,
            size_bytes INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            created_by_name TEXT NOT NULL DEFAULT '',
            created_by_email TEXT NOT NULL DEFAULT '',
            deleted_at TEXT
        );
    SQL);
    studio_seed_library($pdo);
    $ready = true;
    return $pdo;
}

/** Adds seed entries that have never been added. An entry someone edited or removed is left alone. */
function studio_seed_library(PDO $pdo): void
{
    $path = __DIR__ . '/studio-seed.json';
    $seed = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (!is_array($seed)) {
        return;
    }
    $have = array_flip($pdo->query('SELECT seed_key FROM studio_library WHERE seed_key IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
    $new = array_filter($seed, static fn(array $s): bool => !isset($have[$s['key']]));
    if ($new === []) {
        return;
    }
    $pdo->beginTransaction();
    $ins = $pdo->prepare('INSERT OR IGNORE INTO studio_library (seed_key, type, pillar, title, short, body, bullets, updated_at, updated_by_name) VALUES (?,?,?,?,?,?,?,?,?)');
    foreach ($new as $s) {
        $ins->execute([$s['key'], $s['type'], $s['pillar'], $s['title'], $s['short'] ?? '', $s['body'] ?? '', json_encode($s['bullets'] ?? [], JSON_UNESCAPED_UNICODE), studio_now(), 'CodeBlue']);
    }
    $pdo->commit();
}

function studio_now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function studio_text(mixed $v, int $max): string
{
    if (!is_scalar($v)) {
        return '';
    }
    $s = str_replace(["\r\n", "\r"], "\n", (string) $v);
    $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
    return mb_substr($s, 0, $max);
}

function studio_num(mixed $v, float $min, float $max, float $default): float
{
    return is_numeric($v) && is_finite((float) $v) ? round(max($min, min($max, (float) $v)), 3) : $default;
}

/** A stored design, with any first-release colors swapped for the standard ones. */
function studio_read_doc(string $json): mixed
{
    return json_decode(strtr($json, STUDIO_OLD_COLORS), true);
}

/** The nearest approved color; null stays null (no fill). */
function studio_color(mixed $v): ?string
{
    if (!is_string($v) || !preg_match('/^#[0-9a-f]{6}$/i', $v)) {
        return null;
    }
    $v = strtoupper($v);
    $v = STUDIO_OLD_COLORS[$v] ?? $v;
    if (in_array($v, STUDIO_COLORS, true)) {
        return $v;
    }
    $rgb = sscanf($v, '#%2x%2x%2x');
    $best = STUDIO_COLORS[0];
    $bestD = PHP_INT_MAX;
    foreach (STUDIO_COLORS as $c) {
        $o = sscanf($c, '#%2x%2x%2x');
        $d = ($rgb[0] - $o[0]) ** 2 + ($rgb[1] - $o[1]) ** 2 + ($rgb[2] - $o[2]) ** 2;
        if ($d < $bestD) {
            $bestD = $d;
            $best = $c;
        }
    }
    return $best;
}

/** Only the portal's own pictures: an uploaded asset, or a file under /assets/. */
function studio_image_src(mixed $v): string
{
    $s = is_string($v) ? $v : '';
    if (preg_match('#^asset:\d{1,9}$#', $s) || (preg_match('#^/assets/[A-Za-z0-9_/.-]+\.(png|jpe?g|webp)$#', $s) && !str_contains($s, '..'))) {
        return $s;
    }
    return '';
}

function studio_clean_element(mixed $e): ?array
{
    if (!is_array($e)) {
        return null;
    }
    $type = $e['type'] ?? '';
    $out = [
        'type' => $type,
        'x' => studio_num($e['x'] ?? 0, -20000, 20000, 0),
        'y' => studio_num($e['y'] ?? 0, -20000, 20000, 0),
        'w' => studio_num($e['w'] ?? 10, 0.5, 20000, 10),
        'h' => studio_num($e['h'] ?? 10, 0.5, 20000, 10),
        'rot' => studio_num($e['rot'] ?? 0, -360, 360, 0),
        'op' => studio_num($e['op'] ?? 1, 0.05, 1, 1),
    ];
    if (!empty($e['locked'])) {
        $out['locked'] = true;
    }
    if ($type === 'text') {
        $out['text'] = studio_text($e['text'] ?? '', 8000);
        $out['font'] = in_array($e['font'] ?? '', STUDIO_FONTS, true) ? $e['font'] : 'body';
        $out['size'] = studio_num($e['size'] ?? 12, 3, 2000, 12);
        $out['color'] = studio_color($e['color'] ?? '') ?? STUDIO_COLORS[0];
        $out['align'] = in_array($e['align'] ?? '', ['left', 'center', 'right'], true) ? $e['align'] : 'left';
        $out['lh'] = studio_num($e['lh'] ?? 1.2, 0.7, 3, 1.2);
        $out['track'] = studio_num($e['track'] ?? 0, -100, 800, 0);
        if (!empty($e['bold'])) {
            $out['bold'] = true;
        }
        // Bold words inside a paragraph: [start, end) character ranges.
        $runs = [];
        foreach (array_slice(is_array($e['runs'] ?? null) ? $e['runs'] : [], 0, 200) as $r) {
            if (is_array($r) && count($r) === 2 && is_numeric($r[0] ?? null) && is_numeric($r[1] ?? null) && $r[1] > $r[0] && $r[0] >= 0) {
                $runs[] = [(int) $r[0], (int) $r[1]];
            }
        }
        if ($runs !== []) {
            $out['runs'] = $runs;
        }
        return $out;
    }
    if ($type === 'image') {
        $out['src'] = studio_image_src($e['src'] ?? '');
        $out['fit'] = ($e['fit'] ?? '') === 'contain' ? 'contain' : 'cover';
        $out['r'] = studio_num($e['r'] ?? 0, 0, 5000, 0);
        $out['fx'] = studio_num($e['fx'] ?? 0.5, 0, 1, 0.5);
        $out['fy'] = studio_num($e['fy'] ?? 0.5, 0, 1, 0.5);
        $out['iw'] = studio_num($e['iw'] ?? 0, 0, 40000, 0);
        $out['ih'] = studio_num($e['ih'] ?? 0, 0, 40000, 0);
        if (!empty($e['logo'])) {
            $out['logo'] = true;
        }
        return $out;
    }
    if ($type === 'vec') {
        $shape = $e['shape'] ?? '';
        if (!in_array($shape, ['rect', 'ellipse', 'line', 'graphic', 'icon', 'qr'], true)) {
            return null;
        }
        $out['shape'] = $shape;
        foreach (['fill', 'stroke'] as $k) {
            $c = studio_color($e[$k] ?? null);
            if ($c !== null) {
                $out[$k] = $c;
            }
        }
        $out['sw'] = studio_num($e['sw'] ?? 0, 0, 500, 0);
        $out['r'] = studio_num($e['r'] ?? 0, 0, 5000, 0);
        if ($shape === 'graphic') {
            if (!in_array($e['name'] ?? '', STUDIO_GRAPHICS, true)) {
                return null;
            }
            $out['name'] = $e['name'];
        } elseif ($shape === 'icon') {
            $out['name'] = (string) preg_replace('/[^a-z0-9-]/', '', is_string($e['name'] ?? null) ? $e['name'] : '');
        } elseif ($shape === 'qr') {
            $out['text'] = studio_text($e['text'] ?? '', 500);
        }
        return $out;
    }
    return null;
}

/** Rebuilds a design from known fields only. Responds 400 if it isn't a design at all. */
function studio_clean_doc(mixed $doc): array
{
    if (!is_array($doc) || !is_array($doc['pages'] ?? null) || $doc['pages'] === []) {
        marketing_respond(400, ['ok' => false, 'error' => 'That design is empty or unreadable.']);
    }
    if (count($doc['pages']) > STUDIO_MAX_PAGES) {
        marketing_respond(400, ['ok' => false, 'error' => 'A design can have up to ' . STUDIO_MAX_PAGES . ' pages.']);
    }
    $unit = in_array($doc['unit'] ?? '', ['in', 'mm', 'px'], true) ? $doc['unit'] : 'in';
    $out = [
        'format' => (string) preg_replace('/[^a-z0-9-]/', '', is_string($doc['format'] ?? null) ? $doc['format'] : 'custom'),
        'w' => studio_num($doc['w'] ?? 612, 36, 8640, 612),
        'h' => studio_num($doc['h'] ?? 792, 36, 8640, 792),
        'unit' => $unit,
        'bleed' => $unit === 'px' ? 0 : studio_num($doc['bleed'] ?? 0, 0, 36, 0),
        'pages' => [],
    ];
    foreach ($doc['pages'] as $p) {
        $els = [];
        foreach (array_slice(is_array($p['els'] ?? null) ? $p['els'] : [], 0, STUDIO_MAX_ELEMENTS) as $e) {
            $c = studio_clean_element($e);
            if ($c !== null) {
                $els[] = $c;
            }
        }
        $page = ['bg' => studio_color($p['bg'] ?? null) ?? '#FFFFFF', 'els' => $els];
        $notes = studio_text($p['notes'] ?? '', 5000);
        if ($notes !== '') {
            $page['notes'] = $notes;
        }
        $out['pages'][] = $page;
    }
    return $out;
}

/** A small JPEG/PNG data URL made by the editor, or ''. */
function studio_clean_thumb(mixed $v): string
{
    return is_string($v) && strlen($v) < 200000 && preg_match('#^data:image/(jpeg|png);base64,[A-Za-z0-9+/=]+$#', $v) ? $v : '';
}

function studio_design_row(array $r, bool $withDoc = false): array
{
    $out = [
        'id' => (int) $r['id'],
        'kind' => $r['kind'],
        'title' => $r['title'],
        'format' => $r['format'],
        'thumb' => $r['thumb'],
        'version' => (int) $r['version'],
        'page_count' => (int) $r['page_count'],
        'created_by_name' => $r['created_by_name'],
        'created_by_email' => $r['created_by_email'],
        'updated_at' => $r['updated_at'],
        'updated_by_name' => $r['updated_by_name'],
        'deleted_at' => $r['deleted_at'],
    ];
    if ($withDoc) {
        $out['doc'] = studio_read_doc((string) $r['doc_json']);
    }
    return $out;
}

function studio_require_design(PDO $pdo, int $id, bool $includeDeleted = false): array
{
    $stmt = $pdo->prepare('SELECT * FROM studio_designs WHERE id = ?' . ($includeDeleted ? '' : ' AND deleted_at IS NULL'));
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        marketing_respond(404, ['ok' => false, 'error' => 'That design was not found. It may have been removed.']);
    }
    return $row;
}

function studio_library_row(array $r): array
{
    return [
        'id' => (int) $r['id'], 'type' => $r['type'], 'pillar' => $r['pillar'], 'title' => $r['title'],
        'short' => $r['short'], 'body' => $r['body'], 'bullets' => json_decode((string) $r['bullets'], true) ?: [],
        'updated_at' => $r['updated_at'], 'updated_by_name' => $r['updated_by_name'],
    ];
}

function studio_asset_row(array $r): array
{
    return [
        'id' => (int) $r['id'], 'src' => 'asset:' . $r['id'], 'category' => $r['category'], 'name' => $r['name'],
        'w' => (int) $r['width'], 'h' => (int) $r['height'], 'created_by_name' => $r['created_by_name'],
    ];
}

function studio_asset_path(int $id, string $ext, bool $thumb = false): string
{
    return __DIR__ . '/../data/studio-assets/' . $id . ($thumb ? '_t.jpg' : '.' . $ext);
}

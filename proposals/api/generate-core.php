<?php
declare(strict_types=1);

/**
 * proposals/api/generate-core.php
 *
 * Writes (or rewrites) a proposal's content with Claude.
 *
 * Division of labor -- this is what keeps every proposal on brand:
 *   - The MODEL writes words only: titles, summaries, value statements,
 *     program explanation, timeline, next steps, and it organizes the line
 *     items it finds in the sources into product groups and matches
 *     pictures to products.
 *   - The PAGE (proposals/brand.js + proposal-doc.css) owns every visual
 *     decision -- logo, colors, fonts, cover, layout, footer -- for each of
 *     the two proposal types, and does all pricing math. The model never
 *     sees or chooses styling, and never totals money.
 *
 * Pricing integrity: quantities and unit prices must be copied from the
 * sources exactly; anything the model can't find is left null and listed in
 * rep_notes for the rep to fill in, never estimated.
 *
 * Content shape (stored in proposals.content_json; the page renders it):
 * {
 *   title, subtitle, executive_summary,
 *   situation: { heading, body, challenges[] },
 *   solution_overview: { heading, body },
 *   outcomes: [ { title, detail } ],
 *   program: { name, summary, included[] } | null,
 *   product_groups: [ { heading, intro, items: [ { name, manufacturer,
 *       part_number, description, value, qty, unit_price|null,
 *       billing: one-time|monthly|annual, image_id|null } ] } ],
 *   investment_note, timeline: [ { phase, detail } ],
 *   why_codeblue[], next_steps[], assumptions[], rep_notes[]
 * }
 */

require_once __DIR__ . '/sources-core.php';
require_once __DIR__ . '/brand-knowledge.php';

final class ProposalsGenerateError extends RuntimeException {}

const PROPOSALS_MAX_PDFS_PER_RUN = 6;
const PROPOSALS_MAX_IMAGES_SHOWN = 12;

/**
 * Uses proposals/api/anthropic-config.php if present, otherwise the key the
 * Prospecting agent already uses (relationships/api/anthropic-config.php),
 * so no second key is needed. Optional 'proposal_model' overrides 'model'.
 */
function proposals_anthropic_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    foreach ([__DIR__ . '/anthropic-config.php', __DIR__ . '/../../relationships/api/anthropic-config.php'] as $path) {
        if (is_file($path)) {
            $cfg = require $path;
            $key = (string) ($cfg['api_key'] ?? '');
            if ($key !== '' && !str_contains($key, 'REPLACE-ME')) {
                return $config = $cfg;
            }
        }
    }
    throw new ProposalsGenerateError('The AI key isn\'t set up on the server yet (relationships/api/anthropic-config.php or proposals/api/anthropic-config.php).');
}

function proposals_anthropic_messages(array $body, int $timeoutSeconds = 420): array
{
    $config = proposals_anthropic_config();
    $ch = curl_init((string) ($config['api_url'] ?? 'https://api.anthropic.com/v1/messages'));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_HTTPHEADER => [
            'x-api-key: ' . $config['api_key'],
            'anthropic-version: 2023-06-01',
            'content-type: application/json',
        ],
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw = curl_exec($ch);
    $errNo = curl_errno($ch);
    $errStr = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errNo !== 0) {
        throw new ProposalsGenerateError("Couldn't reach the AI service (cURL error $errNo): $errStr");
    }
    $decoded = json_decode((string) $raw, true);
    if ($status < 200 || $status >= 300) {
        $msg = is_array($decoded) ? (string) ($decoded['error']['message'] ?? '') : '';
        throw new ProposalsGenerateError("The AI service returned HTTP $status" . ($msg !== '' ? ": $msg" : '.'));
    }
    if (!is_array($decoded)) {
        throw new ProposalsGenerateError('The AI service returned an unreadable response.');
    }
    if (($decoded['stop_reason'] ?? '') === 'refusal') {
        throw new ProposalsGenerateError('The AI declined to write this proposal. Check the sources for anything unusual and try again.');
    }
    return $decoded;
}

function proposals_system_prompt(): string
{
    return "You write customer-facing solution proposals for CodeBlue Technology, a technology solutions provider. "
        . "Reps give you their quote data (often a bare ConnectWise Sell export of part numbers, names and prices) plus context: "
        . "notes, spec sheets, vendor pages and the customer's situation. You turn that into a persuasive, accurate proposal "
        . "with clear value statements and, where it applies, an explanation of the CodeBlue program the customer is joining.\n\n"
        . "Hard rules:\n"
        . "1. Prices and quantities are copied exactly from the sources. Never estimate, round, discount, total or invent a price. "
        . "If an item's price or quantity isn't in the sources, use null and add a rep_notes entry naming the item. "
        . "unit_price is the customer's per-unit SELL price: never use or mention cost, margin, markup or vendor cost columns. "
        . "If a quote shows only an extended (line total) price, divide by quantity only when the division is exact, otherwise use null and add a rep note.\n"
        . "2. Include every billable line item from the quote sources exactly once. Do not add products that aren't in the sources "
        . "(you may describe optional add-ons only if the rep asks).\n"
        . "3. Never invent facts about CodeBlue (certifications, years in business, staff counts, response-time guarantees, awards) "
        . "or about products (specs, warranties, compliance claims). Use the approved company facts, the program copy and the sources only.\n"
        . "4. Never invent facts about the customer. If the sources say little about their situation, write the situation section "
        . "in general terms that fit the solution, and add a rep_notes entry suggesting what to add.\n"
        . "5. Formatting, colors, logos and layout are handled by the page, not by you. Write plain text: no Markdown, no HTML, "
        . "no emoji. Separate paragraphs inside a string with a blank line (\\n\\n).\n"
        . "6. Reply with ONE JSON object and nothing else, exactly matching the schema you are given.";
}

/** The JSON shape the model must return, with guidance per field. */
function proposals_schema_text(): string
{
    return <<<'TXT'
{
  "title": "Proposal title, e.g. 'Network Security Refresh for Smith & Co.' (max ~70 chars)",
  "subtitle": "One line under the title naming the solution or program",
  "executive_summary": "2-3 short paragraphs (1 for a brief proposal): the customer's goal, what we propose, and the outcome",
  "situation": { "heading": "e.g. 'Where You Are Today'", "body": "1-2 paragraphs", "challenges": ["3-5 short bullet phrases"] },
  "solution_overview": { "heading": "e.g. 'Our Recommended Solution'", "body": "1-2 paragraphs on how the pieces work together" },
  "outcomes": [ { "title": "2-5 word business outcome", "detail": "one sentence on why it matters to this customer" } ],
  "program": { "name": "program name", "summary": "1 paragraph explaining the program", "included": ["what the customer gets, 5-12 bullets"] } or null,
  "product_groups": [
    { "heading": "Category, e.g. 'Network Security'", "intro": "one sentence on what this group does for the customer",
      "items": [ { "name": "Customer-friendly product name", "manufacturer": "brand or empty string",
                   "part_number": "exact part number / SKU from the sources or empty string",
                   "description": "one plain sentence: what it is",
                   "value": "one sentence value statement tied to this customer's situation",
                   "qty": 1, "unit_price": 123.45 or null, "billing": "one-time" | "monthly" | "annual",
                   "image_id": id of the matching picture from the picture list, or null } ] }
  ],
  "investment_note": "1-2 sentences framing the investment (no numbers, the page shows the totals)",
  "timeline": [ { "phase": "short phase name", "detail": "one sentence" } ],
  "why_codeblue": ["3-5 bullets built only from the approved company facts and program copy"],
  "next_steps": ["3-4 concrete steps, e.g. review, sign, schedule kickoff"],
  "assumptions": ["scope assumptions and dependencies taken from the sources; empty list if none"],
  "rep_notes": ["notes for the REP ONLY (never shown to the customer): missing prices, guesses you had to avoid, what context would strengthen the proposal"]
}
TXT;
}

function proposals_pref_instructions(array $prefs, string $type): string
{
    $tone = [
        'executive' => 'Tone: executive. Lead with business outcomes and cost of risk; minimal jargon; tight sentences.',
        'consultative' => 'Tone: consultative. Warm, advisory, shows we understand their situation; balanced business and technical detail.',
        'technical' => 'Tone: technical. Written for an IT-savvy reader; more product capability detail, still in plain sentences.',
    ][$prefs['tone']] ?? '';
    $length = [
        'brief' => 'Length: brief. Executive summary 1 paragraph; 3 outcomes; 3 challenges; 3-4 timeline phases; one-sentence intros.',
        'standard' => 'Length: standard. Executive summary 2 paragraphs; 3-5 outcomes; 4-5 challenges.',
        'detailed' => 'Length: detailed. Executive summary 3 paragraphs; 5-6 outcomes; fuller solution overview and timeline.',
    ][$prefs['length']] ?? '';

    $off = [];
    $labels = [
        'executive_summary' => 'executive_summary', 'situation' => 'situation', 'solution_overview' => 'solution_overview',
        'outcomes' => 'outcomes', 'program' => 'program', 'timeline' => 'timeline', 'why_codeblue' => 'why_codeblue',
        'next_steps' => 'next_steps', 'assumptions' => 'assumptions',
    ];
    foreach ($labels as $k => $field) {
        if (empty($prefs['sections'][$k])) {
            $off[] = $field;
        }
    }
    $lines = [$tone, $length];
    if ($off !== []) {
        $lines[] = 'The rep turned these sections off; return them empty ("" / [] / null): ' . implode(', ', $off) . '.';
    }
    if (empty($prefs['sections']['products']) && empty($prefs['sections']['investment'])) {
        $lines[] = 'Product detail and investment are hidden in this proposal, but still fill product_groups accurately; the rep may turn them back on.';
    }
    if ($type === 'peoplefirst') {
        $lines[] = 'Proposal type: PeopleFirst Solution. The program section MUST explain the PeopleFirst membership using the approved PeopleFirst copy (you may tighten wording and choose the most relevant benefits; never add benefits). Frame the whole proposal around people and productivity: covered members, predictable monthly cost, one team for everything.';
    } else {
        $lines[] = 'Proposal type: Custom Solution. A solution tailored to this customer\'s specific project. Use the program section only if the sources describe an ongoing service or program (e.g. a managed service, monitoring, or support agreement); otherwise return program: null.';
    }
    return implode("\n", array_filter($lines));
}

/**
 * Builds the user-turn content blocks: PDFs as documents, pictures as
 * images (so the model can see what it's matching), then one text block
 * with settings, rep direction, sources and the schema.
 */
function proposals_build_user_content(PDO $pdo, array $proposal, ?string $instruction): array
{
    $pid = (int) $proposal['id'];
    $prefs = proposals_clean_prefs(json_decode((string) $proposal['prefs_json'], true));
    $type = $proposal['type'] === 'peoplefirst' ? 'peoplefirst' : 'custom';

    $sources = $pdo->query('SELECT * FROM sources WHERE proposal_id = ' . $pid . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    // Pictures placed as marketing elements aren't product pictures, so the model isn't offered them.
    $images = $pdo->query("SELECT * FROM images WHERE proposal_id = " . $pid . " AND origin <> 'element' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

    $blocks = [];
    $pdfCount = 0;
    $textParts = [];
    $n = 0;
    foreach ($sources as $s) {
        $n++;
        $hdr = "SOURCE $n: " . $s['label'] . ' [' . $s['kind'] . ($s['url'] !== '' ? ', ' . $s['url'] : '') . ']';
        if ($s['note'] !== '') {
            $hdr .= "\nRep's note about this source: " . $s['note'];
        }
        if ((int) $s['send_as_document'] === 1) {
            $path = proposals_source_dir((int) $s['id']) . '/source.pdf';
            if ($pdfCount < PROPOSALS_MAX_PDFS_PER_RUN && is_file($path)) {
                $pdfCount++;
                $blocks[] = [
                    'type' => 'document',
                    'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode((string) file_get_contents($path))],
                    'title' => "SOURCE $n: " . $s['label'],
                    'context' => $s['note'] !== '' ? "Rep's note: " . $s['note'] : null,
                ];
                $textParts[] = $hdr . "\n(Attached above as a PDF document titled \"SOURCE $n\".)";
            } else {
                $textParts[] = $hdr . "\n(PDF not included in this run: too many PDFs.)";
            }
            continue;
        }
        $textParts[] = $hdr . "\n<<<\n" . $s['extracted_text'] . "\n>>>";
    }
    // Remove nulls the API won't accept.
    foreach ($blocks as &$b) {
        if (array_key_exists('context', $b) && $b['context'] === null) {
            unset($b['context']);
        }
    }
    unset($b);

    $imageLines = [];
    $shown = 0;
    foreach ($images as $im) {
        $line = 'image_id ' . $im['id'] . ': "' . $im['caption'] . '" (' . $im['origin']
            . ($im['source_url'] !== '' ? ', from ' . parse_url($im['source_url'], PHP_URL_HOST) : '') . ')';
        $path = proposals_image_path((int) $im['id'], $im['ext']);
        if ($shown < PROPOSALS_MAX_IMAGES_SHOWN && is_file($path) && in_array($im['mime'], ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            $shown++;
            $blocks[] = ['type' => 'text', 'text' => "Picture image_id {$im['id']}:"];
            $blocks[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $im['mime'], 'data' => base64_encode((string) file_get_contents($path))]];
            $line .= ' [shown above]';
        }
        $imageLines[] = $line;
    }

    $program = $type === 'peoplefirst' ? proposals_program_peoplefirst() : null;

    $today = $prefs['proposal_date'] !== '' ? $prefs['proposal_date'] : date('Y-m-d');
    $t = [];
    $t[] = "PROPOSAL SETTINGS";
    $t[] = 'Proposal type: ' . (proposals_types()[$type]);
    $t[] = 'Customer: ' . ($proposal['customer_name'] !== '' ? $proposal['customer_name'] : '(not given - infer from the sources if clearly stated, otherwise write "your organization")');
    if ($proposal['contact_name'] !== '') {
        $t[] = 'Prepared for: ' . $proposal['contact_name'] . ($proposal['contact_title'] !== '' ? ', ' . $proposal['contact_title'] : '');
    }
    if ($proposal['sell_quote_number'] !== '') {
        $t[] = 'ConnectWise Sell quote #: ' . $proposal['sell_quote_number'];
    }
    $t[] = 'Date: ' . $today;
    $t[] = proposals_pref_instructions($prefs, $type);
    $t[] = '';
    $t[] = "REP'S DIRECTION (follow it unless it conflicts with the hard rules)";
    $t[] = trim((string) $proposal['rep_prompt']) !== '' ? trim((string) $proposal['rep_prompt']) : '(none)';
    $t[] = '';
    $t[] = 'CODEBLUE VOICE';
    $t[] = proposals_brand_voice();
    $t[] = '';
    $t[] = 'APPROVED COMPANY FACTS (the only things you may claim about CodeBlue)';
    foreach (proposals_company_facts() as $f) {
        $t[] = '- ' . $f;
    }
    if ($program !== null) {
        $t[] = '';
        $t[] = 'APPROVED PEOPLEFIRST PROGRAM COPY';
        $t[] = json_encode($program, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $t[] = '';
    $t[] = 'SOURCES';
    $t[] = $textParts !== [] ? implode("\n\n", $textParts) : '(no sources: work from the rep\'s direction only, leave prices null and say so in rep_notes)';
    $t[] = '';
    $t[] = 'PRODUCT PICTURES AVAILABLE (match a picture to an item only when it clearly shows that product; otherwise null; a picture may be used once)';
    $t[] = $imageLines !== [] ? implode("\n", $imageLines) : '(none)';

    if ($instruction !== null) {
        $currentContent = json_decode((string) $proposal['content_json'], true) ?: [];
        unset($currentContent['blocks']);
        $current = (string) json_encode($currentContent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $t[] = '';
        $t[] = 'CURRENT PROPOSAL (the rep may have edited it by hand; keep their edits)';
        $t[] = $current;
        $t[] = '';
        $t[] = "REVISION REQUEST FROM THE REP";
        $t[] = $instruction;
        $t[] = '';
        $t[] = 'Return the COMPLETE updated proposal JSON. Change only what the request asks for; keep everything else exactly as it is, including every price and quantity (change those only if the request explicitly gives new numbers).';
    } else {
        $t[] = '';
        $t[] = 'Write the proposal now.';
    }
    $t[] = '';
    $t[] = 'JSON SCHEMA';
    $t[] = proposals_schema_text();

    $blocks[] = ['type' => 'text', 'text' => implode("\n", $t)];
    return $blocks;
}

/** First balanced top-level JSON object in $text, decoded. */
function proposals_extract_json(string $text): ?array
{
    $text = trim($text);
    if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $text, $m)) {
        $text = $m[1];
    }
    $start = strpos($text, '{');
    if ($start === false) {
        return null;
    }
    $depth = 0;
    $inStr = false;
    $esc = false;
    $len = strlen($text);
    for ($i = $start; $i < $len; $i++) {
        $c = $text[$i];
        if ($inStr) {
            if ($esc) {
                $esc = false;
            } elseif ($c === '\\') {
                $esc = true;
            } elseif ($c === '"') {
                $inStr = false;
            }
            continue;
        }
        if ($c === '"') {
            $inStr = true;
        } elseif ($c === '{') {
            $depth++;
        } elseif ($c === '}') {
            $depth--;
            if ($depth === 0) {
                $decoded = json_decode(substr($text, $start, $i - $start + 1), true);
                return is_array($decoded) ? $decoded : null;
            }
        }
    }
    return null;
}

/**
 * Marketing elements a rep added to the proposal (content.blocks): approved
 * wording, services, pictures, brand graphics, QR codes and Design Studio
 * pages. Only known kinds and fields are kept; colors are never stored, the
 * page draws them from the brand file. The AI never writes these -- they are
 * carried through a rewrite untouched (see generate.php).
 */
function proposals_clean_blocks(mixed $in, array $validImageIds): array
{
    $sections = ['cover', 'executive_summary', 'situation', 'solution_overview', 'outcomes', 'program', 'products', 'investment', 'timeline', 'why_codeblue', 'assumptions', 'next_steps', 'acceptance'];
    $str = static fn($v, int $max): string => is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    $out = [];
    foreach (array_slice(is_array($in) ? $in : [], 0, 40) as $b) {
        $kind = is_array($b) ? ($b['kind'] ?? '') : '';
        if (!in_array($kind, ['text', 'service', 'picture', 'badge', 'graphic', 'qr', 'page'], true)) {
            continue;
        }
        $o = [
            'id' => (string) preg_replace('/[^a-z0-9]/', '', $str($b['id'] ?? '', 24)) ?: bin2hex(random_bytes(6)),
            'after' => in_array($b['after'] ?? '', $sections, true) ? $b['after'] : 'cover',
            'kind' => $kind,
            'title' => $str($b['title'] ?? '', 160),
        ];
        if ($kind === 'picture' || $kind === 'page') {
            $img = is_numeric($b['image_id'] ?? null) ? (int) $b['image_id'] : 0;
            if (!in_array($img, $validImageIds, true)) {
                continue;
            }
            $o['image_id'] = $img;
            $o['size'] = in_array($b['size'] ?? '', ['s', 'm', 'l'], true) ? $b['size'] : 'm';
        } elseif ($kind === 'graphic') {
            $o['name'] = ($b['name'] ?? '') === 'bands-footer' ? 'bands-footer' : 'rule';
        } elseif ($kind === 'qr') {
            $o['url'] = $str($b['url'] ?? '', 500);
            $o['body'] = $str($b['body'] ?? '', 300);
            if (!preg_match('#^(https?://|mailto:|tel:)#i', $o['url'])) {
                continue;
            }
        } elseif ($kind !== 'badge') {
            $o['body'] = $str($b['body'] ?? '', 4000);
            $o['bullets'] = [];
            foreach (array_slice(is_array($b['bullets'] ?? null) ? $b['bullets'] : [], 0, 20) as $x) {
                if ($str($x, 300) !== '') {
                    $o['bullets'][] = $str($x, 300);
                }
            }
            $o['icon'] = (string) preg_replace('/[^a-z]/', '', $str($b['icon'] ?? '', 20));
        }
        $out[] = $o;
    }
    return $out;
}

/** Coerces model output into the exact stored shape (types, lengths, valid picture ids). */
function proposals_normalize_content(array $c, array $validImageIds): array
{
    $str = static fn($v, int $max = 4000): string => is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    $list = static function ($v, int $maxItems = 20, int $maxLen = 600) use ($str): array {
        $out = [];
        foreach (is_array($v) ? $v : [] as $x) {
            $s = $str($x, $maxLen);
            if ($s !== '') {
                $out[] = $s;
            }
        }
        return array_slice($out, 0, $maxItems);
    };
    $num = static function ($v): ?float {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_string($v)) {
            $v = preg_replace('/[^0-9.\-]/', '', $v);
        }
        return is_numeric($v) ? round((float) $v, 2) : null;
    };

    $out = [
        'title' => $str($c['title'] ?? '', 140),
        'subtitle' => $str($c['subtitle'] ?? '', 200),
        'executive_summary' => $str($c['executive_summary'] ?? ''),
        'situation' => [
            'heading' => $str($c['situation']['heading'] ?? '', 120) ?: 'Where You Are Today',
            'body' => $str($c['situation']['body'] ?? ''),
            'challenges' => $list($c['situation']['challenges'] ?? [], 8, 240),
        ],
        'solution_overview' => [
            'heading' => $str($c['solution_overview']['heading'] ?? '', 120) ?: 'Our Recommended Solution',
            'body' => $str($c['solution_overview']['body'] ?? ''),
        ],
        'outcomes' => [],
        'program' => null,
        'product_groups' => [],
        'investment_note' => $str($c['investment_note'] ?? '', 800),
        'timeline' => [],
        'why_codeblue' => $list($c['why_codeblue'] ?? [], 6, 300),
        'next_steps' => $list($c['next_steps'] ?? [], 6, 300),
        'assumptions' => $list($c['assumptions'] ?? [], 15, 400),
        'rep_notes' => $list($c['rep_notes'] ?? [], 15, 500),
        'blocks' => proposals_clean_blocks($c['blocks'] ?? [], $validImageIds),
    ];
    foreach (is_array($c['outcomes'] ?? null) ? $c['outcomes'] : [] as $o) {
        if (is_array($o) && $str($o['title'] ?? '') !== '') {
            $out['outcomes'][] = ['title' => $str($o['title'], 80), 'detail' => $str($o['detail'] ?? '', 400)];
        }
    }
    $out['outcomes'] = array_slice($out['outcomes'], 0, 8);
    if (is_array($c['program'] ?? null) && $str($c['program']['name'] ?? '') !== '') {
        $out['program'] = [
            'name' => $str($c['program']['name'], 80),
            'summary' => $str($c['program']['summary'] ?? ''),
            'included' => $list($c['program']['included'] ?? [], 16, 300),
        ];
    }
    $usedImages = [];
    foreach (is_array($c['product_groups'] ?? null) ? $c['product_groups'] : [] as $g) {
        if (!is_array($g)) {
            continue;
        }
        $items = [];
        foreach (is_array($g['items'] ?? null) ? $g['items'] : [] as $it) {
            if (!is_array($it) || $str($it['name'] ?? '') === '') {
                continue;
            }
            $img = isset($it['image_id']) && is_numeric($it['image_id']) ? (int) $it['image_id'] : null;
            if ($img !== null && (!in_array($img, $validImageIds, true) || isset($usedImages[$img]))) {
                $img = null;
            }
            if ($img !== null) {
                $usedImages[$img] = true;
            }
            $billing = strtolower($str($it['billing'] ?? 'one-time', 20));
            $billing = match (true) {
                str_starts_with($billing, 'month') => 'monthly',
                str_starts_with($billing, 'ann') || str_starts_with($billing, 'year') => 'annual',
                default => 'one-time',
            };
            $qty = $num($it['qty'] ?? null);
            $items[] = [
                'name' => $str($it['name'], 160),
                'manufacturer' => $str($it['manufacturer'] ?? '', 80),
                'part_number' => $str($it['part_number'] ?? '', 80),
                'description' => $str($it['description'] ?? '', 500),
                'value' => $str($it['value'] ?? '', 500),
                'qty' => $qty,
                'unit_price' => $num($it['unit_price'] ?? null),
                'billing' => $billing,
                'image_id' => $img,
            ];
        }
        if ($items !== []) {
            $out['product_groups'][] = [
                'heading' => $str($g['heading'] ?? '', 100) ?: 'Solution Components',
                'intro' => $str($g['intro'] ?? '', 500),
                'items' => array_slice($items, 0, 80),
            ];
        }
    }
    foreach (is_array($c['timeline'] ?? null) ? $c['timeline'] : [] as $p) {
        if (is_array($p) && $str($p['phase'] ?? '') !== '') {
            $out['timeline'][] = ['phase' => $str($p['phase'], 80), 'detail' => $str($p['detail'] ?? '', 400)];
        }
    }
    $out['timeline'] = array_slice($out['timeline'], 0, 8);
    return $out;
}

/**
 * Runs one generation. Returns [content, tokens_in, tokens_out].
 * Retries once with a "your reply wasn't valid JSON" nudge.
 */
function proposals_generate(PDO $pdo, array $proposal, ?string $instruction): array
{
    $config = proposals_anthropic_config();
    $model = (string) ($config['proposal_model'] ?? $config['model'] ?? 'claude-sonnet-5');
    $content = proposals_build_user_content($pdo, $proposal, $instruction);
    $messages = [['role' => 'user', 'content' => $content]];
    $tokensIn = 0;
    $tokensOut = 0;

    $validImageIds = array_map('intval', $pdo->query('SELECT id FROM images WHERE proposal_id = ' . (int) $proposal['id'])->fetchAll(PDO::FETCH_COLUMN));

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $resp = proposals_anthropic_messages([
            'model' => $model,
            'max_tokens' => 20000,
            'system' => proposals_system_prompt(),
            'messages' => $messages,
        ]);
        $tokensIn += (int) ($resp['usage']['input_tokens'] ?? 0);
        $tokensOut += (int) ($resp['usage']['output_tokens'] ?? 0);
        $text = '';
        foreach ($resp['content'] ?? [] as $blk) {
            if (($blk['type'] ?? '') === 'text') {
                $text .= (string) $blk['text'];
            }
        }
        $json = proposals_extract_json($text);
        if ($json !== null && ($resp['stop_reason'] ?? '') !== 'max_tokens') {
            return [proposals_normalize_content($json, $validImageIds), $tokensIn, $tokensOut];
        }
        if (($resp['stop_reason'] ?? '') === 'max_tokens') {
            throw new ProposalsGenerateError('The proposal ran too long to finish. Choose a shorter length or remove some sources, then try again.');
        }
        $messages[] = ['role' => 'assistant', 'content' => $text !== '' ? $text : '(empty)'];
        $messages[] = ['role' => 'user', 'content' => 'That reply was not a single valid JSON object. Reply again with only the complete JSON object matching the schema.'];
    }
    throw new ProposalsGenerateError('The AI reply could not be read as a proposal. Try again.');
}

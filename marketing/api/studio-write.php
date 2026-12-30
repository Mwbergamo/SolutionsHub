<?php
declare(strict_types=1);

/**
 * marketing/api/studio-write.php -- "Ask Clyde" inside Design Studio.
 *
 * POST { kind: headline|short|paragraph|bullets|rewrite, ask, current, max_chars }
 *   -> { ok, options: [text, ...] }
 *
 * Uses the same Anthropic key, brand voice and approved facts as Proposal
 * Creator (proposals/api/), plus the Studio library's product descriptions,
 * so marketing copy and proposals say the same things. The model returns
 * words only; it never chooses styling.
 */

require_once __DIR__ . '/studio-core.php';
require_once __DIR__ . '/../../proposals/api/brand-knowledge.php';
require_once __DIR__ . '/../../proposals/api/generate-core.php';

$user = marketing_require_login();
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    marketing_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
$pdo = studio_db();
$body = marketing_read_json_body(100000);
$kinds = [
    'headline' => 'a headline of 2 to 7 words',
    'short' => 'one or two sentences, 30 words at most',
    'paragraph' => 'one paragraph of 45 to 80 words',
    'bullets' => '3 to 5 bullet points, each on its own line starting with "• ", 3 to 10 words each',
    'rewrite' => 'a rewrite of the current text, about the same length or shorter, keeping its line structure',
];
$kind = isset($kinds[$body['kind'] ?? '']) ? $body['kind'] : 'short';
$ask = trim(studio_text($body['ask'] ?? '', 2000));
$current = trim(studio_text($body['current'] ?? '', 6000));
$max = (int) studio_num($body['max_chars'] ?? 0, 0, 6000, 0);
if ($ask === '' && $current === '') {
    marketing_respond(400, ['ok' => false, 'error' => 'Tell Clyde what the text should be about.']);
}

$library = '';
foreach ($pdo->query("SELECT title, short, body, bullets FROM studio_library WHERE deleted_at IS NULL ORDER BY type, id LIMIT 200") as $r) {
    $library .= '- ' . $r['title'] . ': ' . trim($r['short'] . ' ' . $r['body']) . ' ' . implode('; ', json_decode((string) $r['bullets'], true) ?: []) . "\n";
}
$pf = proposals_program_peoplefirst();
$system = "You write marketing copy for CodeBlue Technology's printed flyers, slides, signs and social posts.\n\nVOICE\n" . proposals_brand_voice()
    . "\n\nAPPROVED FACTS (the only things you may state about CodeBlue)\n- " . implode("\n- ", proposals_company_facts())
    . "\n- PeopleFirst: " . $pf['summary'] . ' Benefits: ' . implode(' ', $pf['member_benefits'])
    . "\n\nAPPROVED PRODUCT AND SERVICE WORDING\n" . mb_substr($library, 0, 40000)
    . "\n\nRULES\n- Never invent a price, discount, statistic, certification, guarantee, response time, award, customer name or quote. If the request needs one that was not given to you, write around it and put [fill in: what is needed] in its place.\n"
    . "- Facts the employee types in the request may be used as given.\n- Plain text only. No markdown, no quotation marks around the text.\n"
    . '- Reply with JSON only: {"options": ["...", "...", "..."]} with 3 clearly different options.';
$prompt = 'Write ' . $kinds[$kind] . '.' . ($max > 0 ? " Stay under $max characters so it fits the space." : '')
    . ($ask !== '' ? "\n\nRequest: $ask" : '') . ($current !== '' ? "\n\nCurrent text:\n$current" : '');

try {
    $config = proposals_anthropic_config();
    $res = proposals_anthropic_messages([
        'model' => (string) ($config['studio_model'] ?? $config['proposal_model'] ?? $config['model'] ?? 'claude-sonnet-5'),
        'max_tokens' => 4000,
        'system' => $system,
        'messages' => [['role' => 'user', 'content' => $prompt]],
    ], 90);
    $text = '';
    foreach ($res['content'] ?? [] as $block) {
        if (($block['type'] ?? '') === 'text') {
            $text .= $block['text'];
        }
    }
    $json = proposals_extract_json($text);
    $options = [];
    foreach (is_array($json['options'] ?? null) ? $json['options'] : [] as $o) {
        $o = trim(studio_text(is_array($o) ? implode("\n", array_filter($o, 'is_string')) : $o, 6000));
        if ($o !== '') {
            $options[] = $o;
        }
    }
    if ($options === []) {
        throw new ProposalsGenerateError('Clyde didn\'t return usable text. Try again.');
    }
    marketing_respond(200, ['ok' => true, 'options' => array_slice($options, 0, 3)]);
} catch (ProposalsGenerateError $e) {
    marketing_respond(502, ['ok' => false, 'error' => $e->getMessage()]);
}

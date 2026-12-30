<?php
declare(strict_types=1);

/**
 * proposals/api/sources-core.php
 *
 * Turns what a rep supplies into text (and pictures) the proposal writer can
 * use, once, at upload time:
 *
 *   .docx            paragraphs + tables as text; embedded pictures kept
 *   .xlsx / .xlsm    every sheet as tab-separated rows (Sell exports, BOMs)
 *   .pptx            slide text; embedded pictures kept
 *   .csv .txt .md    as-is
 *   .pdf             kept as a file and handed to the model as a PDF
 *                    document at generation time (the model reads layout,
 *                    tables and spec sheets better than any PHP text pull)
 *   .png .jpg .gif .webp   kept as product pictures
 *   web link         page title, description, product data (JSON-LD) and
 *                    readable text; product pictures from the page; a link
 *                    to a PDF or an image is stored as that file
 *
 * Old binary Office formats (.doc .xls .ppt) aren't readable without a
 * converter on shared hosting, so the rep is asked to save as .docx/.xlsx.
 *
 * Every limit below is per proposal or per file and exists to keep a single
 * generation request under the model's request size and the hosting disk.
 */

require_once __DIR__ . '/_util.php';

const PROPOSALS_MAX_UPLOAD_BYTES = 25 * 1024 * 1024;   // per file
const PROPOSALS_MAX_PDF_BYTES = 20 * 1024 * 1024;      // model request limit headroom
const PROPOSALS_MAX_TEXT_CHARS = 60000;                // per source
const PROPOSALS_MAX_SOURCES = 25;                      // per proposal
const PROPOSALS_MAX_IMAGES = 40;                       // per proposal
const PROPOSALS_MAX_IMAGE_BYTES = 8 * 1024 * 1024;
const PROPOSALS_LINK_MAX_BYTES = 6 * 1024 * 1024;
const PROPOSALS_LINK_IMAGES = 4;                       // pictures kept per linked page
const PROPOSALS_DOC_IMAGES = 8;                        // pictures kept per Office file

final class ProposalsSourceError extends RuntimeException {}

function proposals_source_dir(int $sourceId): string
{
    return proposals_data_dir() . '/sources/' . $sourceId;
}

function proposals_image_path(int $imageId, string $ext): string
{
    return proposals_data_dir() . '/images/' . $imageId . '.' . $ext;
}

function proposals_accepted_extensions(): array
{
    return ['pdf', 'docx', 'xlsx', 'xlsm', 'pptx', 'csv', 'txt', 'md', 'png', 'jpg', 'jpeg', 'gif', 'webp'];
}

function proposals_cap_text(string $text, int $max = PROPOSALS_MAX_TEXT_CHARS): string
{
    $text = proposals_to_utf8($text);
    // Collapse runs of spaces but keep tabs: spreadsheet rows are
    // tab-separated and the columns must stay lined up for the model.
    $text = preg_replace("/[ \x{00A0}]+/u", ' ', $text) ?? $text;
    $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
    $text = preg_replace("/\n +/", "\n", $text) ?? $text;
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    $text = trim($text);
    if (mb_strlen($text) > $max) {
        $text = mb_substr($text, 0, $max) . "\n[... truncated: the rest of this source was too long to include ...]";
    }
    return $text;
}

function proposals_to_utf8(string $s): string
{
    if ($s === '' || mb_check_encoding($s, 'UTF-8')) {
        return $s;
    }
    $converted = @mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    return is_string($converted) ? $converted : '';
}

// ------------------------------------------------------------------ Office

/** Loads one XML part out of an Office zip as a DOMDocument, or null. */
function proposals_zip_xml(ZipArchive $zip, string $name): ?DOMDocument
{
    $xml = $zip->getFromName($name);
    if ($xml === false || $xml === '') {
        return null;
    }
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    return $ok ? $dom : null;
}

/** Image files inside an Office zip's media folder, biggest first. */
function proposals_zip_media(ZipArchive $zip, string $prefix, int $limit): array
{
    $out = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (!str_starts_with($name, $prefix)) {
            continue;
        }
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            continue;
        }
        $stat = $zip->statIndex($i);
        $size = (int) ($stat['size'] ?? 0);
        if ($size < 8 * 1024 || $size > PROPOSALS_MAX_IMAGE_BYTES) {
            continue; // tiny = icons/bullets/logos
        }
        $out[] = ['name' => $name, 'size' => $size];
    }
    usort($out, fn($a, $b) => $b['size'] <=> $a['size']);
    $out = array_slice($out, 0, $limit);
    $files = [];
    foreach ($out as $m) {
        $bytes = $zip->getFromName($m['name']);
        if ($bytes !== false) {
            $files[] = ['name' => basename($m['name']), 'bytes' => $bytes];
        }
    }
    return $files;
}

/** @return array{text:string, images:array} */
function proposals_extract_docx(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new ProposalsSourceError('That Word document could not be opened.');
    }
    $dom = proposals_zip_xml($zip, 'word/document.xml');
    if ($dom === null) {
        $zip->close();
        throw new ProposalsSourceError('That Word document has no readable body.');
    }
    $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $xp = new DOMXPath($dom);
    $xp->registerNamespace('w', $w);

    $paraText = static function (DOMNode $p) use ($xp): string {
        $s = '';
        foreach ($xp->query('.//w:t|.//w:tab|.//w:br|.//w:cr', $p) as $n) {
            $s .= match ($n->localName) {
                't' => $n->textContent,
                'tab' => "\t",
                default => "\n",
            };
        }
        return $s;
    };

    $lines = [];
    $body = $xp->query('/w:document/w:body')->item(0);
    if ($body !== null) {
        foreach ($body->childNodes as $node) {
            if (!($node instanceof DOMElement)) {
                continue;
            }
            if ($node->localName === 'p') {
                $t = $paraText($node);
                $style = $xp->query('./w:pPr/w:pStyle/@w:val', $node)->item(0);
                $isHeading = $style !== null && stripos($style->nodeValue, 'heading') !== false;
                $isList = $xp->query('./w:pPr/w:numPr', $node)->length > 0
                    || ($style !== null && stripos($style->nodeValue, 'list') !== false);
                if (trim($t) !== '') {
                    $lines[] = ($isHeading ? '## ' : ($isList ? '- ' : '')) . $t;
                } else {
                    $lines[] = '';
                }
            } elseif ($node->localName === 'tbl') {
                foreach ($xp->query('./w:tr', $node) as $tr) {
                    $cells = [];
                    foreach ($xp->query('./w:tc', $tr) as $tc) {
                        $parts = [];
                        foreach ($xp->query('./w:p', $tc) as $p) {
                            $parts[] = trim($paraText($p));
                        }
                        $cells[] = trim(implode(' ', array_filter($parts, 'strlen')));
                    }
                    if (implode('', $cells) !== '') {
                        $lines[] = '| ' . implode(' | ', $cells) . ' |';
                    }
                }
                $lines[] = '';
            }
        }
    }
    $images = proposals_zip_media($zip, 'word/media/', PROPOSALS_DOC_IMAGES);
    $zip->close();
    return ['text' => implode("\n", $lines), 'images' => $images];
}

/** Column letters ("AB") -> 0-based index. */
function proposals_col_index(string $ref): int
{
    $letters = preg_replace('/[^A-Z]/', '', strtoupper($ref)) ?? '';
    $n = 0;
    for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
        $n = $n * 26 + (ord($letters[$i]) - 64);
    }
    return max(0, $n - 1);
}

/** @return array{text:string, images:array} */
function proposals_extract_xlsx(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new ProposalsSourceError('That spreadsheet could not be opened.');
    }
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    $shared = [];
    $ss = proposals_zip_xml($zip, 'xl/sharedStrings.xml');
    if ($ss !== null) {
        $xp = new DOMXPath($ss);
        $xp->registerNamespace('s', $ns);
        foreach ($xp->query('/s:sst/s:si') as $si) {
            $t = '';
            foreach ($xp->query('.//s:t', $si) as $tn) {
                $t .= $tn->textContent;
            }
            $shared[] = $t;
        }
    }

    // Sheet names in workbook order, mapped to their part via the rels file.
    $sheets = [];
    $wb = proposals_zip_xml($zip, 'xl/workbook.xml');
    $rels = proposals_zip_xml($zip, 'xl/_rels/workbook.xml.rels');
    $relTargets = [];
    if ($rels !== null) {
        foreach ($rels->getElementsByTagName('Relationship') as $rel) {
            $target = ltrim($rel->getAttribute('Target'), '/');
            $relTargets[$rel->getAttribute('Id')] = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        }
    }
    if ($wb !== null) {
        foreach ($wb->getElementsByTagName('sheet') as $sh) {
            $rid = $sh->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            $state = $sh->getAttribute('state');
            if ($state === 'hidden' || $state === 'veryHidden') {
                continue;
            }
            if (isset($relTargets[$rid])) {
                $sheets[] = ['name' => $sh->getAttribute('name'), 'part' => $relTargets[$rid]];
            }
        }
    }
    if ($sheets === []) {
        for ($i = 1; $i <= 30; $i++) {
            if ($zip->locateName("xl/worksheets/sheet$i.xml") !== false) {
                $sheets[] = ['name' => "Sheet$i", 'part' => "xl/worksheets/sheet$i.xml"];
            }
        }
    }

    $out = [];
    $total = 0;
    foreach ($sheets as $sheet) {
        $xml = $zip->getFromName($sheet['part']);
        if ($xml === false) {
            continue;
        }
        $reader = new XMLReader();
        if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_PARSEHUGE)) {
            continue;
        }
        $rows = [];
        $row = null;
        $cellCol = 0;
        $cellType = '';
        $inValue = false;
        $inInline = false;
        $value = '';
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'row':
                        $row = [];
                        if ($reader->isEmptyElement) {
                            $row = null;
                        }
                        break;
                    case 'c':
                        $cellCol = proposals_col_index((string) $reader->getAttribute('r'));
                        $cellType = (string) $reader->getAttribute('t');
                        $value = '';
                        break;
                    case 'v':
                        $inValue = !$reader->isEmptyElement;
                        break;
                    case 'is':
                        $inInline = true;
                        break;
                }
            } elseif ($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) {
                if ($inValue || $inInline) {
                    $value .= $reader->value;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                switch ($reader->localName) {
                    case 'v':
                        $inValue = false;
                        break;
                    case 'is':
                        $inInline = false;
                        break;
                    case 'c':
                        if ($row !== null && $value !== '') {
                            if ($cellType === 's') {
                                $value = $shared[(int) $value] ?? '';
                            } elseif ($cellType === 'b') {
                                $value = $value === '1' ? 'TRUE' : 'FALSE';
                            } elseif ($cellType === '' || $cellType === 'n') {
                                if (is_numeric($value) && str_contains($value, 'E') === false) {
                                    $f = (float) $value;
                                    $value = (abs($f - round($f)) < 1e-9) ? (string) (int) round($f) : rtrim(rtrim(number_format($f, 4, '.', ''), '0'), '.');
                                }
                            }
                            $row[$cellCol] = str_replace(["\t", "\r", "\n"], ' ', trim($value));
                        }
                        break;
                    case 'row':
                        if (is_array($row) && $row !== []) {
                            ksort($row);
                            $max = max(array_keys($row));
                            $cells = [];
                            for ($i = 0; $i <= $max; $i++) {
                                $cells[] = $row[$i] ?? '';
                            }
                            $line = rtrim(implode("\t", $cells));
                            if (trim($line) !== '') {
                                $rows[] = $line;
                            }
                        }
                        $row = null;
                        break;
                }
            }
            if (count($rows) >= 3000) {
                $rows[] = '[... more rows not shown ...]';
                break;
            }
        }
        $reader->close();
        if ($rows !== []) {
            $block = '### Sheet: ' . $sheet['name'] . " (tab-separated)\n" . implode("\n", $rows);
            $out[] = $block;
            $total += strlen($block);
            if ($total > PROPOSALS_MAX_TEXT_CHARS * 2) {
                break;
            }
        }
    }
    $images = proposals_zip_media($zip, 'xl/media/', PROPOSALS_DOC_IMAGES);
    $zip->close();
    return ['text' => implode("\n\n", $out), 'images' => $images];
}

/** @return array{text:string, images:array} */
function proposals_extract_pptx(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new ProposalsSourceError('That PowerPoint file could not be opened.');
    }
    $slides = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m)) {
            $slides[(int) $m[1]] = $name;
        }
    }
    ksort($slides);
    $out = [];
    foreach ($slides as $num => $part) {
        $dom = proposals_zip_xml($zip, $part);
        if ($dom === null) {
            continue;
        }
        $paras = [];
        foreach ($dom->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main', 'p') as $p) {
            $t = '';
            foreach ($p->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main', 't') as $tn) {
                $t .= $tn->textContent;
            }
            if (trim($t) !== '') {
                $paras[] = $t;
            }
        }
        if ($paras !== []) {
            $out[] = "### Slide $num\n" . implode("\n", $paras);
        }
    }
    $images = proposals_zip_media($zip, 'ppt/media/', PROPOSALS_DOC_IMAGES);
    $zip->close();
    return ['text' => implode("\n\n", $out), 'images' => $images];
}

// ------------------------------------------------------------------ images

/**
 * Validates and stores one picture for a proposal; returns the new image
 * row id, or null if it isn't a usable picture (too small, not an image,
 * a banner/strip shape, or the proposal is at its picture limit).
 * Very large pictures are scaled down to 1600 px so exports stay light.
 */
function proposals_store_image(PDO $pdo, int $proposalId, ?int $sourceId, string $origin, string $bytes, string $caption, string $sourceUrl = '', int $minSide = 120, float $maxAspect = 4.5, int $maxPixels = 1600): ?int
{
    if ($bytes === '' || strlen($bytes) > PROPOSALS_MAX_IMAGE_BYTES) {
        return null;
    }
    $count = (int) $pdo->query('SELECT COUNT(*) FROM images WHERE proposal_id = ' . $proposalId)->fetchColumn();
    if ($count >= PROPOSALS_MAX_IMAGES) {
        return null;
    }
    $info = @getimagesizefromstring($bytes);
    if ($info === false) {
        return null;
    }
    [$w, $h] = [(int) $info[0], (int) $info[1]];
    $mime = (string) ($info['mime'] ?? '');
    if ($w < $minSide || $h < $minSide) {
        return null;
    }
    if ($w / max(1, $h) > $maxAspect || $h / max(1, $w) > $maxAspect) {
        return null; // banners, dividers (rack gear is wide, so uploads allow more)
    }

    $ext = match ($mime) {
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        default => '',
    };
    if ($ext === '') {
        return null;
    }

    // Normalize: scale down big ones; turn gif/webp into png (Word export
    // and older PDF viewers handle png/jpg everywhere).
    $needsScale = max($w, $h) > $maxPixels;
    if (($needsScale || $ext === 'gif' || $ext === 'webp') && function_exists('imagecreatefromstring')) {
        $img = @imagecreatefromstring($bytes);
        if ($img !== false) {
            if ($needsScale) {
                $scale = $maxPixels / max($w, $h);
                $nw = max(1, (int) round($w * $scale));
                $nh = max(1, (int) round($h * $scale));
                $dst = imagecreatetruecolor($nw, $nh);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagedestroy($img);
                $img = $dst;
                [$w, $h] = [$nw, $nh];
            }
            ob_start();
            if ($ext === 'jpg') {
                imagejpeg($img, null, 86);
            } else {
                imagesavealpha($img, true);
                imagepng($img, null, 6);
                $ext = 'png';
                $mime = 'image/png';
            }
            $bytes = (string) ob_get_clean();
            imagedestroy($img);
        }
    }

    // Skip a picture this proposal already has (same bytes).
    $hash = md5($bytes);
    foreach ($pdo->query('SELECT id, ext FROM images WHERE proposal_id = ' . $proposalId)->fetchAll(PDO::FETCH_ASSOC) as $ex) {
        $p = proposals_image_path((int) $ex['id'], $ex['ext']);
        if (is_file($p) && filesize($p) === strlen($bytes) && md5_file($p) === $hash) {
            return null;
        }
    }

    $stmt = $pdo->prepare('INSERT INTO images (proposal_id, source_id, origin, caption, ext, mime, width, height, size_bytes, source_url, created_at)
        VALUES (:p, :s, :o, :c, :e, :m, :w, :h, :b, :u, :t)');
    $stmt->execute([
        ':p' => $proposalId, ':s' => $sourceId, ':o' => $origin, ':c' => mb_substr(trim($caption), 0, 200),
        ':e' => $ext, ':m' => $mime, ':w' => $w, ':h' => $h, ':b' => strlen($bytes), ':u' => mb_substr($sourceUrl, 0, 1000),
        ':t' => proposals_now(),
    ]);
    $id = (int) $pdo->lastInsertId();
    $dir = dirname(proposals_image_path($id, $ext));
    if (!is_dir($dir)) {
        mkdir($dir, 0770, true);
    }
    if (file_put_contents(proposals_image_path($id, $ext), $bytes) === false) {
        $pdo->exec('DELETE FROM images WHERE id = ' . $id);
        return null;
    }
    return $id;
}

// ------------------------------------------------------------------ web links

/** True if $ip is a public, routable address (no LAN, loopback, link-local, metadata). */
function proposals_ip_is_public(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/**
 * Fetches a public http(s) URL with redirects followed by hand (each hop
 * re-checked), the connection pinned to the address that was checked (no
 * DNS-rebinding into the server's own network), and a size cap.
 *
 * @return array{status:int, type:string, body:string, url:string}
 */
function proposals_http_get(string $url, int $maxBytes = PROPOSALS_LINK_MAX_BYTES, int $timeout = 20): array
{
    for ($hop = 0; $hop < 5; $hop++) {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new ProposalsSourceError('Only http:// and https:// links can be added.');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, [80, 443, 8080, 8443], true)) {
            throw new ProposalsSourceError('That link uses a port that isn\'t allowed.');
        }
        $hostForDns = trim($host, '[]');
        $ips = filter_var($hostForDns, FILTER_VALIDATE_IP) ? [$hostForDns] : (gethostbynamel($hostForDns) ?: []);
        if ($ips === []) {
            throw new ProposalsSourceError("Couldn't find the site $host.");
        }
        foreach ($ips as $ip) {
            if (!proposals_ip_is_public($ip)) {
                throw new ProposalsSourceError('That link points to a private network address and can\'t be fetched.');
            }
        }

        $body = '';
        $tooBig = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$hostForDns . ':' . $port . ':' . $ips[0]],
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 CodeBlueProposalCreator/1.0',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,application/pdf,image/*;q=0.9,*/*;q=0.8', 'Accept-Language: en-US,en;q=0.9'],
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooBig, $maxBytes): int {
                $body .= $chunk;
                if (strlen($body) > $maxBytes) {
                    $tooBig = true;
                    return 0;
                }
                return strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $errNo = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = strtolower((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
        $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);

        if ($tooBig) {
            throw new ProposalsSourceError('That page or file is larger than ' . (int) ($maxBytes / 1048576) . ' MB.');
        }
        if ($errNo !== 0) {
            throw new ProposalsSourceError("Couldn't load that link (network error $errNo).");
        }
        if ($status >= 300 && $status < 400 && $location !== '') {
            $url = $location;
            continue;
        }
        return ['status' => $status, 'type' => $type, 'body' => $body, 'url' => $url];
    }
    throw new ProposalsSourceError('That link redirected too many times.');
}

function proposals_abs_url(string $base, string $rel): string
{
    $rel = trim(html_entity_decode($rel, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($rel === '' || str_starts_with($rel, 'data:') || str_starts_with($rel, 'javascript:')) {
        return '';
    }
    if (preg_match('#^https?://#i', $rel)) {
        return $rel;
    }
    $b = parse_url($base);
    $scheme = $b['scheme'] ?? 'https';
    $host = $b['host'] ?? '';
    $port = isset($b['port']) ? ':' . $b['port'] : '';
    if (str_starts_with($rel, '//')) {
        return $scheme . ':' . $rel;
    }
    if (str_starts_with($rel, '/')) {
        return "$scheme://$host$port$rel";
    }
    $path = $b['path'] ?? '/';
    $dir = preg_replace('#/[^/]*$#', '/', $path) ?? '/';
    return "$scheme://$host$port$dir$rel";
}

/**
 * Reads a product/vendor web page: title, description, schema.org Product
 * data, readable text and picture candidates (best first).
 *
 * @return array{title:string, text:string, images:array<int,array{url:string,caption:string}>}
 */
function proposals_parse_html(string $html, string $pageUrl): array
{
    $html = proposals_to_utf8($html);
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_PARSEHUGE);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $xp = new DOMXPath($dom);

    $meta = static function (string $q) use ($xp): string {
        $n = $xp->query($q)->item(0);
        return $n instanceof DOMElement ? trim($n->getAttribute('content')) : '';
    };
    $title = $meta('//meta[@property="og:title"]') ?: trim((string) ($xp->query('//title')->item(0)?->textContent ?? ''));
    $desc = $meta('//meta[@property="og:description"]') ?: $meta('//meta[@name="description"]');

    $images = [];
    $addImg = static function (string $src, string $caption) use (&$images, $pageUrl): void {
        $abs = proposals_abs_url($pageUrl, $src);
        if ($abs === '' || preg_match('/\.svg(\?|$)/i', $abs)) {
            return;
        }
        foreach ($images as $im) {
            if ($im['url'] === $abs) {
                return;
            }
        }
        $images[] = ['url' => $abs, 'caption' => $caption];
    };

    // schema.org Product data (most manufacturer and distributor pages have it).
    $productLines = [];
    foreach ($xp->query('//script[@type="application/ld+json"]') as $s) {
        $data = json_decode(trim($s->textContent), true);
        if (!is_array($data)) {
            continue;
        }
        $stack = [$data];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (!is_array($node)) {
                continue;
            }
            $t = $node['@type'] ?? '';
            $isProduct = (is_string($t) && strcasecmp($t, 'Product') === 0) || (is_array($t) && in_array('Product', $t, true));
            if ($isProduct) {
                $name = is_string($node['name'] ?? null) ? $node['name'] : '';
                $brand = is_array($node['brand'] ?? null) ? (string) ($node['brand']['name'] ?? '') : (string) ($node['brand'] ?? '');
                $productLines[] = trim('Product: ' . $name
                    . ($brand !== '' ? " | Brand: $brand" : '')
                    . (!empty($node['sku']) && is_scalar($node['sku']) ? ' | SKU: ' . $node['sku'] : '')
                    . (!empty($node['mpn']) && is_scalar($node['mpn']) ? ' | MPN: ' . $node['mpn'] : ''));
                if (is_string($node['description'] ?? null)) {
                    $productLines[] = strip_tags($node['description']);
                }
                $img = $node['image'] ?? null;
                foreach ((array) $img as $one) {
                    if (is_string($one)) {
                        $addImg($one, $name);
                    } elseif (is_array($one) && is_string($one['url'] ?? null)) {
                        $addImg($one['url'], $name);
                    }
                }
            }
            foreach ($node as $v) {
                if (is_array($v)) {
                    $stack[] = $v;
                }
            }
        }
    }

    $og = $meta('//meta[@property="og:image"]') ?: $meta('//meta[@property="og:image:url"]');
    if ($og !== '') {
        $addImg($og, $title);
    }
    $tw = $meta('//meta[@name="twitter:image"]');
    if ($tw !== '') {
        $addImg($tw, $title);
    }

    // In-page pictures that look like product shots (not logos/icons/ads).
    $skip = '/logo|icon|sprite|badge|avatar|pixel|spacer|banner|flag|rating|star|social|facebook|twitter|linkedin|youtube|payment|cart|arrow|loader|placeholder/i';
    foreach ($xp->query('//img') as $img) {
        if (!($img instanceof DOMElement)) {
            continue;
        }
        $src = $img->getAttribute('data-src') ?: $img->getAttribute('data-original') ?: $img->getAttribute('src');
        $srcset = $img->getAttribute('srcset') ?: $img->getAttribute('data-srcset');
        if ($srcset !== '') {
            // take the widest candidate
            $best = '';
            $bestW = 0;
            foreach (explode(',', $srcset) as $cand) {
                $bits = preg_split('/\s+/', trim($cand));
                $wv = isset($bits[1]) ? (int) $bits[1] : 0;
                if ($bits[0] !== '' && $wv >= $bestW) {
                    $best = $bits[0];
                    $bestW = $wv;
                }
            }
            if ($best !== '') {
                $src = $best;
            }
        }
        $alt = trim($img->getAttribute('alt'));
        $cls = $img->getAttribute('class') . ' ' . $img->getAttribute('id');
        $wAttr = (int) $img->getAttribute('width');
        if ($src === '' || preg_match($skip, $src . ' ' . $alt . ' ' . $cls) || ($wAttr > 0 && $wAttr < 150)) {
            continue;
        }
        $addImg($src, $alt !== '' ? $alt : $title);
        if (count($images) >= 14) {
            break;
        }
    }

    // Readable text: drop chrome, keep block structure.
    foreach (['script', 'style', 'noscript', 'svg', 'nav', 'footer', 'header', 'form', 'iframe', 'template', 'button', 'aside'] as $tag) {
        $nodes = [];
        foreach ($dom->getElementsByTagName($tag) as $n) {
            $nodes[] = $n;
        }
        foreach ($nodes as $n) {
            $n->parentNode?->removeChild($n);
        }
    }
    $root = $xp->query('//main')->item(0) ?? $xp->query('//article')->item(0) ?? $xp->query('//body')->item(0);
    $text = '';
    if ($root !== null) {
        $blocks = ['p', 'div', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'tr', 'br', 'section', 'table', 'dd', 'dt', 'ul', 'ol'];
        foreach ($blocks as $tag) {
            $list = [];
            foreach ($root->getElementsByTagName($tag) as $n) {
                $list[] = $n;
            }
            foreach ($list as $n) {
                $prefix = in_array($tag, ['h1', 'h2', 'h3', 'h4'], true) ? "\n## " : ($tag === 'li' ? "\n- " : "\n");
                $n->insertBefore($dom->createTextNode($prefix), $n->firstChild);
            }
        }
        foreach ($root->getElementsByTagName('td') as $n) {
            $n->appendChild($dom->createTextNode(' | '));
        }
        $text = $root->textContent;
    }

    $parts = [];
    if ($title !== '') {
        $parts[] = 'Page title: ' . $title;
    }
    $parts[] = 'URL: ' . $pageUrl;
    if ($desc !== '') {
        $parts[] = 'Description: ' . $desc;
    }
    if ($productLines !== []) {
        $parts[] = "Structured product data:\n" . implode("\n", array_unique($productLines));
    }
    $parts[] = "Page text:\n" . $text;

    return ['title' => $title, 'text' => implode("\n", $parts), 'images' => $images];
}

/** Downloads up to $limit usable pictures from candidate URLs into the proposal. */
function proposals_download_images(PDO $pdo, int $proposalId, int $sourceId, array $candidates, int $limit): int
{
    $kept = 0;
    foreach (array_slice($candidates, 0, 10) as $c) {
        if ($kept >= $limit) {
            break;
        }
        try {
            $r = proposals_http_get($c['url'], PROPOSALS_MAX_IMAGE_BYTES, 12);
        } catch (ProposalsSourceError $e) {
            continue;
        }
        if ($r['status'] < 200 || $r['status'] >= 300) {
            continue;
        }
        if (proposals_store_image($pdo, $proposalId, $sourceId, 'link', $r['body'], (string) $c['caption'], $c['url'], 200, 6.5) !== null) {
            $kept++;
        }
    }
    return $kept;
}

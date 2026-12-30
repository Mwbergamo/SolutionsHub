<?php
declare(strict_types=1);

/**
 * proposals/api/elements.php -- pictures brought into a proposal from
 * Marketing's Design Studio (added 2026-12-30).
 *
 * POST ?action=image  multipart: proposal_id, file, caption, key, use
 *   use = element  a placed picture or a whole Design Studio page
 *         product  a library picture used as a product picture
 *   key = where it came from (asset:12, /assets/..., design:5:v3:p0). Adding the
 *         same one again reuses the stored copy.
 *   -> { ok, image_id, images }
 *
 * The proposal keeps its own copy, so it never changes when the library or
 * the design does. Wording and services come from marketing/api/studio.php.
 */

require_once __DIR__ . '/sources-core.php';

$pdo = proposals_db();
$user = proposals_require_login();
if (($_GET['action'] ?? '') !== 'image' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    proposals_respond(400, ['ok' => false, 'error' => 'Unknown action.']);
}
$id = (int) ($_POST['proposal_id'] ?? 0);
proposals_require($pdo, $id);
$origin = ($_POST['use'] ?? '') === 'product' ? 'marketing' : 'element';
$key = 'studio:' . mb_substr((string) preg_replace('#[^A-Za-z0-9:/._-]#', '', (string) ($_POST['key'] ?? '')), 0, 200);

$find = $pdo->prepare('SELECT id FROM images WHERE proposal_id = ? AND origin = ? AND source_url = ?');
$find->execute([$id, $origin, $key]);
$imageId = (int) $find->fetchColumn();
if ($imageId === 0) {
    $f = $_FILES['file'] ?? null;
    if (!is_array($f) || (int) $f['error'] !== UPLOAD_ERR_OK) {
        proposals_respond(400, ['ok' => false, 'error' => 'The picture didn\'t arrive. Try again.']);
    }
    $bytes = (string) file_get_contents($f['tmp_name']);
    $imageId = (int) proposals_store_image($pdo, $id, null, $origin, $bytes, (string) ($_POST['caption'] ?? ''), $key, 20, 20.0, 2600);
    if ($imageId === 0) {
        // Already here under another name? Use that copy.
        foreach ($pdo->query('SELECT id, ext FROM images WHERE proposal_id = ' . $id)->fetchAll(PDO::FETCH_ASSOC) as $ex) {
            $p = proposals_image_path((int) $ex['id'], $ex['ext']);
            if (is_file($p) && md5_file($p) === md5($bytes)) {
                $imageId = (int) $ex['id'];
                break;
            }
        }
    }
    if ($imageId === 0) {
        proposals_respond(400, ['ok' => false, 'error' => 'That picture couldn\'t be added. A proposal can hold ' . PROPOSALS_MAX_IMAGES . ' pictures.']);
    }
    proposals_touch($pdo, $id, $user);
}
$i = $pdo->prepare('SELECT * FROM images WHERE proposal_id = ? ORDER BY id');
$i->execute([$id]);
proposals_respond(200, ['ok' => true, 'image_id' => $imageId, 'images' => array_map('proposals_image_row', $i->fetchAll(PDO::FETCH_ASSOC))]);

<?php
declare(strict_types=1);

/**
 * marketing/api/studio.php -- Design Studio's API. Every signed-in employee
 * can use all of it (Michael, 2026-12-30). See studio-core.php for storage
 * and the brand rules applied on save.
 *
 * Designs    GET  list | get&id | trash | versions&id | version&id
 *            POST create {title, doc, thumb, kind} | save {id, version, doc, thumb, force_version?}
 *                 rename {id, title} | duplicate {id, kind?, title?} | remove {id} | restore {id}
 * Library    GET  library
 *            POST library_save {id?, type, pillar, title, short, body, bullets[]} | library_remove {id}
 * Pictures   GET  assets | asset&id[&thumb=1]
 *            POST asset_upload (multipart: file, category, name) | asset_remove {id}
 */

require_once __DIR__ . '/studio-core.php';

$user = marketing_require_login();
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close(); // the editor loads many pictures at once; don't make them queue on the session lock
}
$pdo = studio_db();
$action = (string) ($_GET['action'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$postActions = ['create', 'save', 'rename', 'duplicate', 'remove', 'restore', 'library_save', 'library_remove', 'asset_upload', 'asset_remove'];
if (in_array($action, $postActions, true) !== $isPost) {
    marketing_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$body = [];
if ($isPost && $action !== 'asset_upload') {
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > STUDIO_MAX_DOC_BYTES) {
        marketing_respond(413, ['ok' => false, 'error' => 'This design is too large to save.']);
    }
    $body = marketing_read_json_body(STUDIO_MAX_DOC_BYTES);
}
$id = (int) ($isPost ? ($body['id'] ?? 0) : ($_GET['id'] ?? 0));
$cleanTitle = static function (mixed $v): string {
    $t = trim((string) preg_replace('/\s+/u', ' ', studio_text($v, 140)));
    return $t !== '' ? $t : 'Untitled design';
};
$encode = static fn(array $doc): string => (string) json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
$insert = static function (string $kind, string $title, array $doc, string $thumb) use ($pdo, $user, $encode): array {
    $now = studio_now();
    $stmt = $pdo->prepare('INSERT INTO studio_designs (kind, title, format, doc_json, thumb, page_count, created_at, created_by_name, created_by_email, updated_at, updated_by_name) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([$kind, $title, $doc['format'], $encode($doc), $thumb, count($doc['pages']), $now, $user['name'], $user['email'], $now, $user['name']]);
    return studio_require_design($pdo, (int) $pdo->lastInsertId());
};

switch ($action) {
    case 'list':
        $rows = $pdo->query("SELECT id, kind, title, format, thumb, version, page_count, created_by_name, created_by_email, updated_at, updated_by_name, deleted_at FROM studio_designs WHERE deleted_at IS NULL ORDER BY updated_at DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
        marketing_respond(200, ['ok' => true, 'user' => $user, 'designs' => array_map('studio_design_row', $rows)]);

    case 'trash':
        $rows = $pdo->query("SELECT id, kind, title, format, thumb, version, page_count, created_by_name, created_by_email, updated_at, updated_by_name, deleted_at FROM studio_designs WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        marketing_respond(200, ['ok' => true, 'designs' => array_map('studio_design_row', $rows)]);

    case 'get':
        marketing_respond(200, ['ok' => true, 'user' => $user, 'design' => studio_design_row(studio_require_design($pdo, $id), true)]);

    case 'create':
        $kind = ($body['kind'] ?? '') === 'template' ? 'template' : 'design';
        $row = $insert($kind, $cleanTitle($body['title'] ?? ''), studio_clean_doc($body['doc'] ?? null), studio_clean_thumb($body['thumb'] ?? ''));
        marketing_respond(200, ['ok' => true, 'design' => studio_design_row($row)]);

    case 'save':
        $doc = studio_clean_doc($body['doc'] ?? null);
        $pdo->exec('BEGIN IMMEDIATE');
        $row = studio_require_design($pdo, $id);
        if ((int) $row['version'] !== (int) ($body['version'] ?? 0)) {
            $pdo->exec('ROLLBACK');
            marketing_respond(409, ['ok' => false, 'conflict' => true, 'error' => ($row['updated_by_name'] ?: 'Someone') . ' saved a newer copy of this design.']);
        }
        // Keep the copy being replaced, at most one per 5 minutes (always when restoring an old version).
        $stmt = $pdo->prepare('SELECT saved_at FROM studio_versions WHERE design_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$id]);
        $last = $stmt->fetchColumn();
        if (!empty($body['force_version']) || $last === false || strtotime((string) $last) < time() - 300) {
            $pdo->prepare('INSERT INTO studio_versions (design_id, doc_json, saved_at, saved_by_name) VALUES (?,?,?,?)')->execute([$id, $row['doc_json'], studio_now(), $row['updated_by_name']]);
            $pdo->prepare('DELETE FROM studio_versions WHERE design_id = ? AND id NOT IN (SELECT id FROM studio_versions WHERE design_id = ? ORDER BY id DESC LIMIT ' . STUDIO_KEEP_VERSIONS . ')')->execute([$id, $id]);
        }
        $thumb = studio_clean_thumb($body['thumb'] ?? '');
        $pdo->prepare('UPDATE studio_designs SET doc_json = ?, format = ?, page_count = ?, thumb = ?, version = version + 1, updated_at = ?, updated_by_name = ? WHERE id = ?')
            ->execute([$encode($doc), $doc['format'], count($doc['pages']), $thumb !== '' ? $thumb : $row['thumb'], studio_now(), $user['name'], $id]);
        $pdo->exec('COMMIT');
        marketing_respond(200, ['ok' => true, 'version' => (int) $row['version'] + 1]);

    case 'rename':
        studio_require_design($pdo, $id);
        $title = $cleanTitle($body['title'] ?? '');
        $pdo->prepare('UPDATE studio_designs SET title = ?, updated_at = ?, updated_by_name = ? WHERE id = ?')->execute([$title, studio_now(), $user['name'], $id]);
        marketing_respond(200, ['ok' => true, 'title' => $title]);

    case 'duplicate':
        $row = studio_require_design($pdo, $id);
        $kind = ($body['kind'] ?? '') === 'template' ? 'template' : 'design';
        $title = isset($body['title']) ? $cleanTitle($body['title']) : ($row['kind'] === 'template' ? $row['title'] : $cleanTitle($row['title'] . ' (copy)'));
        $copy = $insert($kind, $title, studio_clean_doc(json_decode((string) $row['doc_json'], true)), $row['thumb']);
        marketing_respond(200, ['ok' => true, 'design' => studio_design_row($copy)]);

    case 'remove':
        studio_require_design($pdo, $id);
        $pdo->prepare('UPDATE studio_designs SET deleted_at = ?, deleted_by_name = ? WHERE id = ?')->execute([studio_now(), $user['name'], $id]);
        marketing_respond(200, ['ok' => true]);

    case 'restore':
        studio_require_design($pdo, $id, true);
        $pdo->prepare('UPDATE studio_designs SET deleted_at = NULL, deleted_by_name = NULL WHERE id = ?')->execute([$id]);
        marketing_respond(200, ['ok' => true]);

    case 'versions':
        studio_require_design($pdo, $id);
        $stmt = $pdo->prepare('SELECT id, saved_at, saved_by_name FROM studio_versions WHERE design_id = ? ORDER BY id DESC');
        $stmt->execute([$id]);
        marketing_respond(200, ['ok' => true, 'versions' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);

    case 'version':
        $stmt = $pdo->prepare('SELECT doc_json FROM studio_versions WHERE id = ?');
        $stmt->execute([$id]);
        $json = $stmt->fetchColumn();
        if ($json === false) {
            marketing_respond(404, ['ok' => false, 'error' => 'That version is no longer kept.']);
        }
        marketing_respond(200, ['ok' => true, 'doc' => json_decode((string) $json, true)]);

    case 'library':
        $rows = $pdo->query('SELECT * FROM studio_library WHERE deleted_at IS NULL ORDER BY type, pillar, id')->fetchAll(PDO::FETCH_ASSOC);
        marketing_respond(200, ['ok' => true, 'pillars' => marketing_pillars(), 'items' => array_map('studio_library_row', $rows)]);

    case 'library_save':
        $type = in_array($body['type'] ?? '', ['wording', 'product'], true) ? $body['type'] : 'wording';
        $pillar = in_array($body['pillar'] ?? '', marketing_pillar_ids(), true) ? $body['pillar'] : 'general';
        $title = trim(studio_text($body['title'] ?? '', 140));
        $short = trim(studio_text($body['short'] ?? '', 300));
        $text = trim(studio_text($body['body'] ?? '', 4000));
        $bullets = array_values(array_filter(array_map(static fn($b): string => trim(studio_text($b, 200)), array_slice(is_array($body['bullets'] ?? null) ? $body['bullets'] : [], 0, 20)), static fn(string $b): bool => $b !== ''));
        if ($title === '' || ($short === '' && $text === '' && $bullets === [])) {
            marketing_respond(400, ['ok' => false, 'error' => 'Add a name and some wording.']);
        }
        $vals = [$type, $pillar, $title, $short, $text, json_encode($bullets, JSON_UNESCAPED_UNICODE), studio_now(), $user['name']];
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE studio_library SET type=?, pillar=?, title=?, short=?, body=?, bullets=?, updated_at=?, updated_by_name=? WHERE id=? AND deleted_at IS NULL');
            $stmt->execute([...$vals, $id]);
            if ($stmt->rowCount() === 0) {
                marketing_respond(404, ['ok' => false, 'error' => 'That entry was removed.']);
            }
        } else {
            $pdo->prepare('INSERT INTO studio_library (type, pillar, title, short, body, bullets, updated_at, updated_by_name) VALUES (?,?,?,?,?,?,?,?)')->execute($vals);
            $id = (int) $pdo->lastInsertId();
        }
        $row = $pdo->query('SELECT * FROM studio_library WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        marketing_respond(200, ['ok' => true, 'item' => studio_library_row($row)]);

    case 'library_remove':
        $pdo->prepare('UPDATE studio_library SET deleted_at = ?, updated_by_name = ? WHERE id = ?')->execute([studio_now(), $user['name'], $id]);
        marketing_respond(200, ['ok' => true]);

    case 'assets':
        $rows = $pdo->query('SELECT * FROM studio_assets WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC);
        marketing_respond(200, ['ok' => true, 'assets' => array_map('studio_asset_row', $rows)]);

    case 'asset':
        // A removed picture still loads, so designs already using it don't break.
        $stmt = $pdo->prepare('SELECT * FROM studio_assets WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $path = $row === false ? '' : studio_asset_path($id, $row['ext']);
        $mime = $row === false ? '' : ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$row['ext']];
        if (!empty($_GET['thumb']) && $row !== false && is_file(studio_asset_path($id, '', true))) {
            $path = studio_asset_path($id, '', true);
            $mime = 'image/jpeg';
        }
        if ($path === '' || !is_file($path)) {
            marketing_respond(404, ['ok' => false, 'error' => 'Picture not found.']);
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=604800, immutable');
        readfile($path);
        exit;

    case 'asset_upload':
        $f = $_FILES['file'] ?? null;
        $err = is_array($f) ? (int) $f['error'] : UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || ($err === UPLOAD_ERR_OK && $f['size'] > STUDIO_ASSET_MAX_BYTES)) {
            marketing_respond(400, ['ok' => false, 'error' => 'That picture is too large. The limit is 25 MB.']);
        }
        if ($err !== UPLOAD_ERR_OK) {
            marketing_respond(400, ['ok' => false, 'error' => 'No picture was received. Try again.']);
        }
        $info = @getimagesize($f['tmp_name']);
        $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if ($ext === null || $info[0] < 1 || $info[1] < 1) {
            marketing_respond(400, ['ok' => false, 'error' => 'Use a PNG, JPG or WebP picture.']);
        }
        $dir = dirname(studio_asset_path(1, 'x'));
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            marketing_respond(500, ['ok' => false, 'error' => 'Could not create the picture folder on the server.']);
        }
        $category = in_array($_POST['category'] ?? '', ['photo', 'logo', 'product'], true) ? $_POST['category'] : 'photo';
        $name = trim(studio_text($_POST['name'] ?? pathinfo((string) $f['name'], PATHINFO_FILENAME), 120)) ?: 'Picture';
        $pdo->prepare('INSERT INTO studio_assets (category, name, ext, width, height, size_bytes, created_at, created_by_name, created_by_email) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$category, $name, $ext, $info[0], $info[1], (int) $f['size'], studio_now(), $user['name'], $user['email']]);
        $newId = (int) $pdo->lastInsertId();
        if (!move_uploaded_file($f['tmp_name'], studio_asset_path($newId, $ext))) {
            $pdo->exec('DELETE FROM studio_assets WHERE id = ' . $newId);
            marketing_respond(500, ['ok' => false, 'error' => 'Could not save the picture.']);
        }
        // Small preview for the picker. Skipped (the original is used) when the picture is too big for shared-hosting memory.
        if (function_exists('imagecreatefromstring') && $info[0] * $info[1] <= 24000000) {
            $src = @imagecreatefromstring((string) file_get_contents(studio_asset_path($newId, $ext)));
            if ($src !== false) {
                $s = min(1, 320 / max($info[0], $info[1]));
                $tw = max(1, (int) ($info[0] * $s));
                $th = max(1, (int) ($info[1] * $s));
                $t = imagecreatetruecolor($tw, $th);
                imagefill($t, 0, 0, (int) imagecolorallocate($t, 244, 246, 248));
                imagecopyresampled($t, $src, 0, 0, 0, 0, $tw, $th, $info[0], $info[1]);
                imagejpeg($t, studio_asset_path($newId, '', true), 80);
            }
        }
        $row = $pdo->query('SELECT * FROM studio_assets WHERE id = ' . $newId)->fetch(PDO::FETCH_ASSOC);
        marketing_respond(200, ['ok' => true, 'asset' => studio_asset_row($row)]);

    case 'asset_remove':
        $pdo->prepare('UPDATE studio_assets SET deleted_at = ? WHERE id = ?')->execute([studio_now(), $id]);
        marketing_respond(200, ['ok' => true]);
}

marketing_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

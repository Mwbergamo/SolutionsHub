<?php
declare(strict_types=1);

/**
 * proposals/api/images.php?id=N -- streams one product picture after the
 * sign-in check (data/ itself is never served directly).
 */

require_once __DIR__ . '/sources-core.php';

$pdo = proposals_db();
proposals_require_login();

$id = (int) ($_GET['id'] ?? 0);
$stmt = $pdo->prepare('SELECT i.* FROM images i JOIN proposals p ON p.id = i.proposal_id WHERE i.id = :id AND p.deleted_at IS NULL');
$stmt->execute([':id' => $id]);
$im = $stmt->fetch(PDO::FETCH_ASSOC);
if ($im === false) {
    proposals_respond(404, ['ok' => false, 'error' => 'Picture not found.']);
}
$path = proposals_image_path($id, $im['ext']);
if (!is_file($path)) {
    proposals_respond(404, ['ok' => false, 'error' => 'Picture file is missing.']);
}
header('Content-Type: ' . $im['mime']);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($path);

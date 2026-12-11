<?php
declare(strict_types=1);

/**
 * proposals/api/auth.php
 *
 * GET  ?action=me      -> { ok: true, user: { name, email } }  (401 otherwise)
 * POST ?action=logout  -> signs the shared session out
 *
 * Same thin wrapper as marketing/api/auth.php: every signed-in rep can use
 * Proposal Creator.
 */

require_once __DIR__ . '/_util.php';

$action = $_GET['action'] ?? 'me';

if ($action === 'logout') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        proposals_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
    }
    require_once __DIR__ . '/../../auth/session.php';
    auth_logout();
    proposals_respond(200, ['ok' => true]);
}

$user = proposals_require_login();
proposals_respond(200, ['ok' => true, 'user' => $user]);

<?php
/**
 * myday/api/daily-digest.php
 *
 * Admin-only (RELATIONSHIPS_TERRITORY_ADMIN_EMAILS -- today just Michael)
 * view of the Daily Digest email (daily-digest-core.php), so it can be
 * checked in a browser without waiting for the morning cron:
 *
 *   GET  ?action=preview                 -> the signed-in admin's own (team) email, as HTML
 *   GET  ?action=preview&rep=Jake+Bradshaw -> that rep's email, exactly as they'd get it
 *   GET  ?action=status                  -> JSON: recipients + today's send log
 *   POST ?action=send_test&rep=NAME      -> emails that rep's version to the signed-in admin only
 *   POST ?action=send_all  { resend: bool }
 *        -> { ok, today, sent, skipped, failed, results: [{name, email, kind, status, subject, error}] }
 *        Michael's "Send Briefing" button in Relationships (added 2026-12-17): sends today's digest to
 *        everyone now, same as the morning cron. People who already got today's are skipped unless
 *        resend is true. Works on weekends too (the cron skips them; a manual send is deliberate).
 *
 * The real sends happen in daily-digest-cron.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../auth/session.php';
require_once __DIR__ . '/daily-digest-core.php';

auth_start_session();
$sessionUser = auth_current_user();
$email = (string) ($sessionUser['email'] ?? '');
if ($sessionUser === null || !relationships_is_territory_admin_email($email)) {
    http_response_code($sessionUser === null ? 401 : 403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $sessionUser === null ? 'Not signed in.' : 'Only an admin can view the Daily Digest.']);
    exit;
}

$action = (string) ($_GET['action'] ?? 'preview');
$pdo = relationships_db();

/** The roster name for ?rep=, or the signed-in admin's own roster entry. */
function daily_digest_requested_name(array $data, string $adminEmail): ?string
{
    $rep = trim((string) ($_GET['rep'] ?? ''));
    foreach ($data['recipients'] as $name => $r) {
        if ($rep !== '' ? strcasecmp($name, $rep) === 0 : strcasecmp($r['email'], $adminEmail) === 0) {
            return $name;
        }
    }
    return null;
}

try {
    if ($action === 'preview') {
        $data = daily_digest_build($pdo);
        $name = daily_digest_requested_name($data, $email);
        if ($name === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "No such rep. Recipients: " . implode(', ', array_keys($data['recipients']));
            exit;
        }
        $mail = daily_digest_email_for($data, $name);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo $mail['html'];
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if ($action === 'status') {
        $today = daily_digest_today();
        $stmt = $pdo->prepare('SELECT recipient_name, recipient_email, kind, status, error, subject, sent_at FROM daily_digest_log WHERE digest_date = :d ORDER BY recipient_name');
        $stmt->execute([':d' => $today]);
        echo json_encode(['ok' => true, 'today' => $today, 'recipients' => array_values(daily_digest_recipients()), 'log' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    if ($action === 'send_test') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $data = daily_digest_build($pdo);
        $name = daily_digest_requested_name($data, $email);
        if ($name === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'No such rep.']);
            exit;
        }
        $mail = daily_digest_email_for($data, $name);
        [$mailer, $fromName] = daily_digest_mailer();
        $subject = '[Test: ' . $name . '] ' . str_replace(["\r", "\n"], ' ', $mail['subject']);
        $mailer->send($email, $subject, $mail['html'], null, $fromName, true);
        echo json_encode(['ok' => true, 'sent_to' => $email, 'subject' => $subject]);
        exit;
    }

    if ($action === 'send_all') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $body = json_decode((string) file_get_contents('php://input'), true);
        $resend = is_array($body) && !empty($body['resend']);
        set_time_limit(300);
        $data = daily_digest_build($pdo);
        [$mailer, $fromName] = daily_digest_mailer();
        $res = daily_digest_send_all($pdo, $data, $mailer, $fromName, ['force' => $resend]);
        echo json_encode(['ok' => true, 'today' => $data['today']] + $res);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}

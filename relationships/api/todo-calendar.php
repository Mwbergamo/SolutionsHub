<?php
/**
 * relationships/api/todo-calendar.php
 *
 * "Add to Outlook" for to-dos -- see todo-calendar-core.php.
 *
 * GET  ?action=status
 *   -> { ok: true, events: [ { source: 'general'|'meeting', todo_id, start_local, end_local }, ... ] }
 *   Every to-do the signed-in rep has put on their own calendar, so the
 *   buttons can show "On calendar · Fri, Dec 18, 9:00 AM".
 *
 * GET  ?action=todo&source=general|meeting&todo_id=N
 *   -> { ok: true, todo: { source, todo_id, description, customer_name, meeting_subject, due_date, done } }
 *   One to-do, for the Add to Outlook picker the Daily Digest email's links
 *   open (index.html?add_to_outlook=general:5) -- that to-do may not be on
 *   the screen the link lands on.
 *
 * POST ?action=add
 *   { source: 'general'|'meeting', todo_id, date: 'YYYY-MM-DD', start: 'HH:MM', minutes: 15|30|45|60|90|120 }
 *   -> { ok: true, event: { source, todo_id, start_local, end_local } }
 *   Puts the to-do on the signed-in rep's Outlook calendar, or moves it if
 *   they already added it.
 */

declare(strict_types=1);

require_once __DIR__ . '/_util.php';
require_once __DIR__ . '/territory-access.php';
require_once __DIR__ . '/todo-calendar-core.php';

$pdo = relationships_db();
$user = relationships_require_login($pdo);
$allowedTerritories = relationships_allowed_territories($pdo);
$action = $_GET['action'] ?? '';

try {
    if ($action === 'status') {
        relationships_respond(200, ['ok' => true, 'events' => relationships_todo_cal_status($pdo, (string) ($user['email'] ?? ''))]);
    }

    if ($action === 'todo') {
        $source = (string) ($_GET['source'] ?? '');
        $todoId = (int) ($_GET['todo_id'] ?? 0);
        $todo = $todoId > 0 ? relationships_todo_cal_load($pdo, $source, $todoId) : null;
        if ($todo === null) {
            relationships_respond(404, ['ok' => false, 'error' => 'That to-do no longer exists.']);
        }
        relationships_require_territory_scope($allowedTerritories, $todo['territory_name']);
        relationships_respond(200, ['ok' => true, 'todo' => [
            'source' => $source,
            'todo_id' => (int) $todo['id'],
            'description' => (string) $todo['description'],
            'customer_name' => (string) $todo['customer_name'],
            'meeting_subject' => $todo['meeting_subject'],
            'due_date' => $todo['due_date'] ? substr((string) $todo['due_date'], 0, 10) : null,
            'done' => !empty($todo['completed_at']) || !empty($todo['removed_at']),
        ]]);
    }

    if ($action === 'add') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            relationships_respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
        }
        $data = relationships_read_json_body();
        $source = (string) ($data['source'] ?? '');
        $todoId = (int) ($data['todo_id'] ?? 0);
        if ($todoId <= 0) {
            relationships_respond(400, ['ok' => false, 'error' => 'Missing to-do.']);
        }
        $todo = relationships_todo_cal_load($pdo, $source, $todoId);
        if ($todo === null) {
            relationships_respond(404, ['ok' => false, 'error' => 'To-do not found.']);
        }
        relationships_require_territory_scope($allowedTerritories, $todo['territory_name']);

        $event = relationships_todo_cal_add(
            $pdo,
            (string) ($user['email'] ?? ''),
            $todo,
            $source,
            (string) ($data['date'] ?? ''),
            (string) ($data['start'] ?? ''),
            (int) ($data['minutes'] ?? 0)
        );
        relationships_respond(200, ['ok' => true, 'event' => $event]);
    }

    relationships_respond(400, ['ok' => false, 'error' => 'Unknown action.']);
} catch (RelationshipsTodoCalendarError $e) {
    relationships_respond($e->httpStatus, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[todo-calendar] ' . $e->getMessage());
    $msg = $e->getMessage();
    if (str_contains($msg, '403') || stripos($msg, 'ErrorAccessDenied') !== false) {
        $msg = 'Outlook refused the request. An admin needs to give the Hub calendar access to your mailbox (the same permission meeting invites use).';
    }
    relationships_respond(502, ['ok' => false, 'error' => 'Couldn’t add it to Outlook: ' . $msg]);
}

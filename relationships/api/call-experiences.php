<?php
/**
 * relationships/api/call-experiences.php
 *
 * Saved Zultys Call Experience configurations -- added 2026-12-07 per Michael.
 *
 * The configurator (/call-experience.html + call-experience.js) is split into two parts:
 *   Sales Questions    answered by Sales, who starts the configuration under a customer and saves it
 *   Service Questions  answered by Service once Sales hands it off; Service sees Sales' answers too
 *
 * status moves forward only:  'sales' --(Sales: "Save & hand off to Service")--> 'service'
 *                             'service' --(Service: "Save & complete")--> 'complete'
 * Answers in either part stay editable at every status (Service can correct a Sales answer).
 *
 * Who can do what (same login + territory rules as Saved Solutions -- the customer must be inside the
 * signed-in rep's territories):
 *   list / get / save   any signed-in Relationships user
 *   delete              the rep who started it, or a territory admin
 *
 * GET  ?action=list&customer_id=N   that customer's configurations, newest first (no answers)
 * GET  ?action=get&id=N             one configuration incl. its answers (state)
 * POST ?action=save   JSON { id (0/omitted = new), customer_id (new only), name?, state (object),
 *                            version (required when id > 0: the version you opened),
 *                            advance? ('service' | 'complete') }
 *      -> { ok, experience }   409 with { ok:false, conflict:true, experience } if someone saved since
 * POST ?action=delete JSON { id }
 */

declare(strict_types=1);

require_once __DIR__ . '/_util.php';
require_once __DIR__ . '/territory-access.php';

const RELATIONSHIPS_CX_STATE_MAX_BYTES = 2 * 1024 * 1024;
const RELATIONSHIPS_CX_STATUSES = ['sales', 'service', 'complete'];

function relationships_cx_customer(PDO $pdo, ?array $allowedTerritories, int $customerId): array
{
    $stmt = $pdo->prepare('SELECT id, name, territory_name FROM customers WHERE id = :id');
    $stmt->execute([':id' => $customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($customer === false) {
        relationships_respond(404, ['ok' => false, 'error' => 'Customer not found.']);
    }
    relationships_require_territory_scope($allowedTerritories, $customer['territory_name']);
    return $customer;
}

const RELATIONSHIPS_CX_SELECT = 'SELECT x.*, c.name AS customer_name FROM call_experiences x JOIN customers c ON c.id = x.customer_id';

function relationships_cx_load(PDO $pdo, ?array $allowedTerritories, int $id): array
{
    $stmt = $pdo->prepare(RELATIONSHIPS_CX_SELECT . ' WHERE x.id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        relationships_respond(404, ['ok' => false, 'error' => 'Call experience not found.']);
    }
    relationships_cx_customer($pdo, $allowedTerritories, (int) $row['customer_id']);
    return $row;
}

function relationships_cx_row(array $r, bool $withState, ?array $viewer = null): array
{
    $out = [
        'id' => (int) $r['id'],
        'customer_id' => (int) $r['customer_id'],
        'customer_name' => $r['customer_name'] ?? '',
        'name' => $r['name'],
        'status' => $r['status'],
        'version' => (int) $r['version'],
        'sales_completed_at' => $r['sales_completed_at'],
        'sales_completed_by_name' => $r['sales_completed_by_name'],
        'service_completed_at' => $r['service_completed_at'],
        'service_completed_by_name' => $r['service_completed_by_name'],
        'created_at' => $r['created_at'],
        'created_by_name' => $r['created_by_name'],
        'updated_at' => $r['updated_at'],
        'updated_by_name' => $r['updated_by_name'],
    ];
    if ($viewer !== null) {
        $out['can_delete'] = (int) $r['created_by_user_id'] === (int) $viewer['id']
            || relationships_is_territory_admin_email($viewer['email'] ?? '');
    }
    if ($withState) {
        $state = json_decode((string) $r['state_json'], true);
        $out['state'] = is_array($state) && $state !== [] ? $state : new stdClass();
    }
    return $out;
}

$pdo = relationships_db();
$user = relationships_require_login($pdo);
$allowedTerritories = relationships_allowed_territories($pdo);
$action = $_GET['action'] ?? '';

// ---------------------------------------------------------------- list
if ($action === 'list') {
    $customerId = (int) ($_GET['customer_id'] ?? 0);
    if ($customerId <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing/invalid customer_id.']);
    }
    relationships_cx_customer($pdo, $allowedTerritories, $customerId);
    $stmt = $pdo->prepare(RELATIONSHIPS_CX_SELECT . ' WHERE x.customer_id = :c ORDER BY x.updated_at DESC, x.id DESC LIMIT 200');
    $stmt->execute([':c' => $customerId]);
    $rows = array_map(static fn (array $r): array => relationships_cx_row($r, false, $user), $stmt->fetchAll(PDO::FETCH_ASSOC));
    relationships_respond(200, ['ok' => true, 'experiences' => $rows]);
}

// ---------------------------------------------------------------- get
if ($action === 'get') {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing/invalid id.']);
    }
    $row = relationships_cx_load($pdo, $allowedTerritories, $id);
    relationships_respond(200, ['ok' => true, 'experience' => relationships_cx_row($row, true, $user)]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    relationships_respond(405, ['ok' => false, 'error' => 'POST required.']);
}

// ---------------------------------------------------------------- save
if ($action === 'save') {
    $data = relationships_read_json_body(RELATIONSHIPS_CX_STATE_MAX_BYTES + 65536);
    $id = (int) ($data['id'] ?? 0);
    $state = $data['state'] ?? null;
    if (!is_array($state)) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing answers (state).']);
    }
    $stateJson = json_encode($state, JSON_UNESCAPED_UNICODE);
    if ($stateJson === false || strlen($stateJson) > RELATIONSHIPS_CX_STATE_MAX_BYTES) {
        relationships_respond(400, ['ok' => false, 'error' => 'The answers are too large to save.']);
    }
    $name = trim((string) ($data['name'] ?? ''));
    $name = mb_substr($name, 0, 200);
    $advance = (string) ($data['advance'] ?? '');
    if ($advance !== '' && !in_array($advance, ['service', 'complete'], true)) {
        relationships_respond(400, ['ok' => false, 'error' => 'Invalid advance value.']);
    }
    $userName = (string) ($user['name'] ?? '');

    if ($id <= 0) {
        // ---- new: always starts in the Sales part
        $customerId = (int) ($data['customer_id'] ?? 0);
        if ($customerId <= 0) {
            relationships_respond(400, ['ok' => false, 'error' => 'Pick a customer first.']);
        }
        relationships_cx_customer($pdo, $allowedTerritories, $customerId);
        if ($advance === 'complete') {
            relationships_respond(400, ['ok' => false, 'error' => 'Sales must hand this off to Service before it can be completed.']);
        }
        $status = $advance === 'service' ? 'service' : 'sales';
        $pdo->prepare(
            'INSERT INTO call_experiences (customer_id, name, status, state_json, sales_completed_at, sales_completed_by_name,
                created_by_user_id, created_by_name, updated_by_user_id, updated_by_name)
             VALUES (:c, :n, :s, :j, :sca, :scb, :u, :un, :u2, :un2)'
        )->execute([
            ':c' => $customerId, ':n' => $name !== '' ? $name : 'Zultys Call Experience', ':s' => $status, ':j' => $stateJson,
            ':sca' => $status === 'service' ? gmdate('Y-m-d H:i:s') : null, ':scb' => $status === 'service' ? $userName : null,
            ':u' => (int) $user['id'], ':un' => $userName, ':u2' => (int) $user['id'], ':un2' => $userName,
        ]);
        $row = relationships_cx_load($pdo, $allowedTerritories, (int) $pdo->lastInsertId());
        relationships_respond(200, ['ok' => true, 'experience' => relationships_cx_row($row, true, $user)]);
    }

    // ---- existing
    $row = relationships_cx_load($pdo, $allowedTerritories, $id);
    $version = (int) ($data['version'] ?? 0);
    if ($version !== (int) $row['version']) {
        relationships_respond(409, [
            'ok' => false, 'conflict' => true,
            'error' => ($row['updated_by_name'] ?: 'Someone') . ' saved this call experience after you opened it. Reload it to see their answers before saving.',
            'experience' => relationships_cx_row($row, false, $user),
        ]);
    }
    $status = $row['status'];
    $sets = ['state_json = :j', 'version = version + 1', "updated_at = datetime('now')", 'updated_by_user_id = :u', 'updated_by_name = :un'];
    $params = [':j' => $stateJson, ':u' => (int) $user['id'], ':un' => $userName, ':id' => $id, ':v' => $version];
    if ($name !== '') {
        $sets[] = 'name = :n';
        $params[':n'] = $name;
    }
    if ($advance === 'service' && $status === 'sales') {
        $sets[] = "status = 'service'";
        $sets[] = "sales_completed_at = datetime('now')";
        $sets[] = 'sales_completed_by_name = :scb';
        $params[':scb'] = $userName;
    } elseif ($advance === 'complete') {
        if ($status === 'sales') {
            relationships_respond(400, ['ok' => false, 'error' => 'Sales must hand this off to Service before it can be completed.']);
        }
        if ($status === 'service') {
            $sets[] = "status = 'complete'";
            $sets[] = "service_completed_at = datetime('now')";
            $sets[] = 'service_completed_by_name = :svb';
            $params[':svb'] = $userName;
        }
    }
    $upd = $pdo->prepare('UPDATE call_experiences SET ' . implode(', ', $sets) . ' WHERE id = :id AND version = :v');
    $upd->execute($params);
    if ($upd->rowCount() === 0) {
        // lost a race with another save between the check above and this update
        $row = relationships_cx_load($pdo, $allowedTerritories, $id);
        relationships_respond(409, [
            'ok' => false, 'conflict' => true,
            'error' => ($row['updated_by_name'] ?: 'Someone') . ' saved this call experience at the same time. Reload it to see their answers before saving.',
            'experience' => relationships_cx_row($row, false, $user),
        ]);
    }
    $row = relationships_cx_load($pdo, $allowedTerritories, $id);
    relationships_respond(200, ['ok' => true, 'experience' => relationships_cx_row($row, true, $user)]);
}

// ---------------------------------------------------------------- delete
if ($action === 'delete') {
    $data = relationships_read_json_body();
    $id = (int) ($data['id'] ?? 0);
    if ($id <= 0) {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing/invalid id.']);
    }
    $row = relationships_cx_load($pdo, $allowedTerritories, $id);
    $isOwner = (int) $row['created_by_user_id'] === (int) $user['id'];
    if (!$isOwner && !relationships_is_territory_admin_email($user['email'] ?? '')) {
        relationships_respond(403, ['ok' => false, 'error' => 'Only ' . ($row['created_by_name'] ?: 'the rep who started this') . ' (or an administrator) can delete it.']);
    }
    $pdo->prepare('DELETE FROM call_experiences WHERE id = :id')->execute([':id' => $id]);
    relationships_respond(200, ['ok' => true]);
}

relationships_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

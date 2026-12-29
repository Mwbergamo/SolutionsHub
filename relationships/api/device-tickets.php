<?php
/**
 * relationships/api/device-tickets.php
 *
 * Service tickets opened from a computer in the Computers list (device-tickets-core.php). Anyone who can
 * see the customer can use it.
 *
 * GET  ?action=form&customer_id=N&computer=NAME
 *      -> { ok, contacts: [{id, name, phone, email}], default_contact_id, existing: [{id, summary, status}] }
 * GET  ?action=requests&customer_id=N -> { ok, requests: [{computer, type}] }: open tickets this feature made, for the icons
 * POST ?action=create { customer_id, type: 'remove'|'checkin', device: {name, os, serial, status, last_contact, last_user},
 *                       contact_id?, description, email_contact }
 *      -> { ok, ticket_id, ticket_url, summary }
 */
declare(strict_types=1);

require_once __DIR__ . '/_util.php';
require_once __DIR__ . '/territory-access.php';
require_once __DIR__ . '/device-tickets-core.php';

$pdo = relationships_db();
$user = relationships_require_login($pdo);
$allowedTerritories = relationships_allowed_territories($pdo);
$action = (string) ($_GET['action'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$data = $isPost ? relationships_read_json_body() : [];

$customer = relationships_contacts_admin_resolve_customer($pdo, (int) ($isPost ? ($data['customer_id'] ?? 0) : ($_GET['customer_id'] ?? 0)));
relationships_require_territory_scope($allowedTerritories, $customer['territory_name']);
$companyId = (int) relationships_contacts_admin_cw_id($customer);
if ($companyId <= 0) {
    relationships_respond(400, ['ok' => false, 'error' => 'This customer is not linked to ConnectWise.']);
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if ($action === 'form' && !$isPost) {
    try {
        $form = device_ticket_contacts($companyId);
        relationships_respond(200, ['ok' => true, 'existing' => device_ticket_existing(device_ticket_open_tickets($companyId), device_ticket_clean((string) ($_GET['computer'] ?? ''), 50))] + $form);
    } catch (Throwable $e) {
        error_log('[relationships/device-tickets] form: ' . $e->getMessage());
        relationships_respond(502, ['ok' => false, 'error' => 'Couldn’t load this customer’s contacts from ConnectWise.']);
    }
}

if ($action === 'requests' && !$isPost) {
    try {
        relationships_respond(200, ['ok' => true, 'requests' => device_ticket_requests(device_ticket_open_tickets($companyId))]);
    } catch (Throwable $e) {
        error_log('[relationships/device-tickets] requests: ' . $e->getMessage());
        relationships_respond(502, ['ok' => false, 'error' => 'Couldn’t check ConnectWise for open requests.']);
    }
}

if ($action === 'create' && $isPost) {
    $type = (string) ($data['type'] ?? '');
    $device = is_array($data['device'] ?? null) ? array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', $data['device']) : [];
    if (!in_array($type, DEVICE_TICKET_TYPES, true) || device_ticket_clean($device['name'] ?? '', 50) === '') {
        relationships_respond(400, ['ok' => false, 'error' => 'Missing the action or the computer name.']);
    }
    $description = mb_substr(trim((string) ($data['description'] ?? '')), 0, 4000);
    if ($type === 'checkin' && $description === '') {
        relationships_respond(400, ['ok' => false, 'error' => 'Add a description.']);
    }
    $contactId = (int) ($data['contact_id'] ?? 0) ?: null;
    try {
        if ($contactId !== null) {
            $contact = relationships_cw_request("/company/contacts/$contactId", ['fields' => 'id,company']);
            if ((int) ($contact['company']['id'] ?? 0) !== $companyId) {
                relationships_respond(400, ['ok' => false, 'error' => 'That contact belongs to a different company.']);
            }
        }
        // relationships_cw_request() never retries a POST, so one press can only make one ticket.
        $ticket = relationships_cw_request('/service/tickets', [], 'POST', device_ticket_payload(
            $type, $companyId, $device, $contactId, $description, !empty($data['email_contact']), (string) ($user['name'] ?? 'a Clyde user')
        ));
    } catch (Throwable $e) {
        error_log('[relationships/device-tickets] create: ' . $e->getMessage());
        relationships_respond(502, ['ok' => false, 'error' => device_ticket_error($e->getMessage())]);
    }
    $id = (int) ($ticket['id'] ?? 0);
    relationships_respond(200, [
        'ok' => true, 'ticket_id' => $id, 'summary' => (string) ($ticket['summary'] ?? ''),
        'ticket_url' => rtrim((string) relationships_cw_config()['base_url'], '/') . '/v4_6_release/services/system_io/Service/fv_sr100_request.rails?service_recid=' . $id,
    ]);
}

relationships_respond(400, ['ok' => false, 'error' => 'Unknown action.']);

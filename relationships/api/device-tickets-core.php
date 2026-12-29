<?php
/**
 * relationships/api/device-tickets-core.php
 *
 * The Computers list's actions menu (Michael, 2026-12-29): each action opens a ConnectWise service ticket
 * for the customer on the Professional Services - RIC board in New. The subject formats are his, so the
 * server builds them; the pop-over only collects the contact, the description and whether to email.
 */
declare(strict_types=1);

require_once __DIR__ . '/connectwise.php';
require_once __DIR__ . '/contacts-admin-core.php';

// Both ids read from the live board, 2026-12-29.
const DEVICE_TICKET_BOARD_ID = 1;       // Professional Services - RIC (17 is its Closed status, not the board)
const DEVICE_TICKET_STATUS_NEW_ID = 16; // New
const DEVICE_TICKET_TYPES = ['remove', 'checkin'];
const DEVICE_TICKET_CHECKIN_TEXT = 'This device is known to be still on contract but shows offline. Please contact the customer to determine if the agent needs to be re-installed or removed';

function device_ticket_clean(string $s, int $max): string
{
    return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s)), 0, $max);
}

function device_ticket_subject(string $type, string $computer, ?DateTimeImmutable $now = null): string
{
    $now ??= new DateTimeImmutable('now');
    return $type === 'remove'
        ? "Device Removal - $computer - Requested " . $now->setTimezone(new DateTimeZone('America/New_York'))->format('n/j/Y')
        : "Requires Attention - $computer - Please contact customer";
}

/** ConnectWise stamps the shared API member on the ticket, so who asked and which machine go in an internal note. */
function device_ticket_internal_note(string $requestedBy, array $device): string
{
    $lines = ['Opened from Clyde by ' . $requestedBy . '.'];
    foreach (['name' => 'Computer', 'os' => 'OS', 'serial' => 'Serial', 'status' => 'Automate status', 'last_contact' => 'Last contact', 'last_user' => 'Last user'] as $key => $label) {
        $v = device_ticket_clean((string) ($device[$key] ?? ''), 120);
        if ($v !== '') {
            $lines[] = "$label: $v";
        }
    }
    return implode("\n", $lines);
}

function device_ticket_payload(string $type, int $companyId, array $device, ?int $contactId, string $description, bool $emailContact, string $requestedBy, ?DateTimeImmutable $now = null): array
{
    $body = [
        'summary' => device_ticket_subject($type, device_ticket_clean((string) ($device['name'] ?? ''), 50), $now),
        'recordType' => 'ServiceTicket',
        'board' => ['id' => DEVICE_TICKET_BOARD_ID],
        'status' => ['id' => DEVICE_TICKET_STATUS_NEW_ID],
        'company' => ['id' => $companyId],
        'initialInternalAnalysis' => device_ticket_internal_note($requestedBy, $device),
        'automaticEmailContactFlag' => $emailContact && $contactId !== null, // the board's own default is on
    ];
    if ($contactId !== null) {
        $body['contact'] = ['id' => $contactId];
    }
    if ($description !== '') {
        $body['initialDescription'] = $description;
    }
    return $body;
}

/** Active contacts for the picker, and the company's default one when ConnectWise names it. */
function device_ticket_contacts(int $companyId): array
{
    $contacts = [];
    foreach (relationships_cw_list('/company/contacts', "company/id=$companyId and inactiveFlag=false", ['id', 'firstName', 'lastName', 'communicationItems'], 200) as $raw) {
        $c = relationships_contacts_admin_shape($raw);
        $name = trim($c['first_name'] . ' ' . $c['last_name']);
        if ($c['id'] > 0 && $name !== '') {
            $contacts[] = ['id' => $c['id'], 'name' => $name, 'phone' => $c['phone'], 'email' => $c['email']];
        }
    }
    usort($contacts, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
    $default = null;
    try {
        $company = relationships_cw_request("/company/companies/$companyId", ['fields' => 'id,defaultContact']);
        $id = (int) ($company['defaultContact']['id'] ?? 0);
        $default = in_array($id, array_column($contacts, 'id'), true) ? $id : null;
    } catch (Throwable $e) {
        // Only a convenience: the rep picks a contact instead.
    }
    return ['contacts' => $contacts, 'default_contact_id' => $default];
}

/** This customer's open tickets on the board that already name the computer, so nobody opens a second one. */
function device_ticket_existing(array $tickets, string $computer): array
{
    $out = [];
    foreach ($tickets as $t) {
        // Whole name only: PC-1 must not match PC-10.
        if ($computer !== '' && preg_match('/(?<![A-Za-z0-9-])' . preg_quote($computer, '/') . '(?![A-Za-z0-9]|-[A-Za-z0-9])/i', (string) ($t['summary'] ?? ''))) {
            $out[] = ['id' => (int) $t['id'], 'summary' => (string) $t['summary'], 'status' => (string) ($t['status']['name'] ?? '')];
        }
    }
    return $out;
}

/** Which computers have an open request, read back from the subjects device_ticket_subject() writes. */
function device_ticket_requests(array $tickets): array
{
    $out = [];
    foreach ($tickets as $t) {
        $s = trim((string) ($t['summary'] ?? ''));
        if (preg_match('/^Device Removal - (.+) - Requested \d/i', $s, $m)) {
            $out[] = ['computer' => $m[1], 'type' => 'remove'];
        } elseif (preg_match('/^Requires Attention - (.+) - Please contact customer/i', $s, $m)) {
            $out[] = ['computer' => $m[1], 'type' => 'checkin'];
        }
    }
    return $out;
}

/** The customer's open tickets on the board. */
function device_ticket_open_tickets(int $companyId): array
{
    return relationships_cw_list('/service/tickets', "company/id=$companyId and closedFlag=false and board/id=" . DEVICE_TICKET_BOARD_ID, ['id', 'summary', 'status'], 200);
}

/** What went wrong, in a sentence a rep can use. The full ConnectWise response goes to the server log. */
function device_ticket_error(string $raw): string
{
    if (str_contains($raw, 'cURL error')) {
        return 'ConnectWise did not confirm the ticket. Check the board for it before trying again, so it isn’t opened twice.';
    }
    $json = json_decode((string) strstr($raw, '{'), true);
    $parts = is_array($json) ? array_filter(array_merge([(string) ($json['message'] ?? '')], array_map(static fn ($e): string => (string) ($e['message'] ?? ''), (array) ($json['errors'] ?? [])))) : [];
    return 'ConnectWise did not accept the ticket' . ($parts === [] ? '.' : ': ' . mb_substr(implode(' ', $parts), 0, 400));
}

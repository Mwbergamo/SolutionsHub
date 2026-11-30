<?php
declare(strict_types=1);

/**
 * mail/graph-calendar.php
 *
 * Creates / updates / cancels Outlook calendar events through the Microsoft
 * Graph API, app-only (client credentials) -- the calendar sibling of
 * mail/graph-mailer.php, and deliberately built the same way (raw curl, no
 * Composer/MSAL, same "small and auditable" style, same
 * mail/mail-config.php credentials).
 *
 * Added 2026-11-30 for Relationships' meeting invites: a rep creating a
 * meeting in the Hub becomes the ORGANIZER of a real Outlook appointment on
 * THEIR OWN calendar (POST /users/{rep}/events); Exchange then sends the
 * invitations to the attendees as that rep, and later edits/cancellations
 * made through this class notify attendees the same way a rep working in
 * Outlook itself would.
 *
 * ENTRA REQUIREMENT (one-time, needs an M365 admin -- this is NOT something
 * the code can do): the app registration whose credentials are in
 * mail/mail-config.php must also be granted the Microsoft Graph
 * **Calendars.ReadWrite APPLICATION permission** with admin consent. It is
 * tenant-wide by default (the app could then write to ANY mailbox's
 * calendar); to limit it to just the reps, add an Exchange Online
 * Application Access Policy (New-ApplicationAccessPolicy) scoped to a
 * mail-enabled security group of those reps -- the same mechanism that can
 * already be used to scope Mail.Send. Until that permission is granted,
 * every call here fails with a 403 ("Access is denied" /
 * ErrorAccessDenied) -- meetings.php records that on the meeting row and
 * the meeting still saves locally; see relationships_meetings_create().
 */

class GraphCalendarException extends Exception {}

class GraphCalendar
{
    /**
     * Graph/Exchange wants a WINDOWS time zone name, not an IANA one.
     * "Eastern Standard Time" is the Windows id for America/New_York and
     * covers daylight saving automatically -- the same Eastern clock every
     * other rep-facing time in this app is already computed in.
     */
    public const WINDOWS_TIME_ZONE = 'Eastern Standard Time';

    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly int $timeoutSeconds = 20
    ) {
        if (!function_exists('curl_init')) {
            throw new GraphCalendarException('PHP curl extension is required.');
        }
    }

    /**
     * Builds the Graph event JSON shared by create and update.
     *
     * @param string $subject
     * @param string $body Plain text (the meeting's notes, verbatim).
     * @param string $startLocal Local Eastern wall-clock "YYYY-MM-DDTHH:MM:SS".
     * @param string $endLocal   Same format.
     * @param array<int,array{email:string,name?:?string}> $attendees
     * @return array<string,mixed>
     */
    public static function buildEventPayload(string $subject, string $body, string $startLocal, string $endLocal, array $attendees): array
    {
        $people = [];
        foreach ($attendees as $a) {
            $entry = ['address' => (string) $a['email']];
            $name = trim((string) ($a['name'] ?? ''));
            if ($name !== '') {
                $entry['name'] = $name;
            }
            $people[] = ['emailAddress' => $entry, 'type' => 'required'];
        }
        return [
            'subject' => $subject,
            'body' => ['contentType' => 'Text', 'content' => $body],
            'start' => ['dateTime' => $startLocal, 'timeZone' => self::WINDOWS_TIME_ZONE],
            'end' => ['dateTime' => $endLocal, 'timeZone' => self::WINDOWS_TIME_ZONE],
            'attendees' => $people,
        ];
    }

    /**
     * Creates the event on $organizerUpn's calendar. Exchange sends the
     * invitations to $attendees as that mailbox. $transactionId makes the
     * call idempotent (Graph ignores a repeat create carrying the same
     * transactionId for the same user), so a retried request after a
     * timeout can't double-book.
     *
     * @return array{id:string}
     */
    public function createEvent(string $organizerUpn, array $payload, string $transactionId): array
    {
        $payload['transactionId'] = $transactionId;
        [$status, $body] = $this->request('POST', $this->eventsUrl($organizerUpn), $payload);
        $data = json_decode($body, true);
        if (($status !== 201 && $status !== 200) || !is_array($data) || empty($data['id'])) {
            throw new GraphCalendarException('createEvent failed (' . $status . '): ' . $this->errorText($data, $body));
        }
        return ['id' => (string) $data['id']];
    }

    /**
     * PATCHes the event. Because the caller is the organizer, Exchange
     * re-notifies attendees about the change on its own (a time/subject/
     * attendee-list change goes out as an updated invitation).
     */
    public function updateEvent(string $organizerUpn, string $eventId, array $payload): void
    {
        [$status, $body] = $this->request('PATCH', $this->eventsUrl($organizerUpn) . '/' . rawurlencode($eventId), $payload);
        if ($status !== 200) {
            $data = json_decode($body, true);
            throw new GraphCalendarException('updateEvent failed (' . $status . '): ' . $this->errorText($data, $body));
        }
    }

    /**
     * Cancels the event. With attendees, POST .../cancel sends each of them
     * a cancellation (the event stays on the organizer's calendar marked
     * cancelled, exactly like cancelling in Outlook). A meeting with NO
     * attendees can't be "cancelled" in Exchange's sense (there is nobody
     * to notify and the cancel call rejects it), so that case is deleted
     * outright instead.
     */
    public function cancelEvent(string $organizerUpn, string $eventId, string $comment, bool $hasAttendees): void
    {
        $url = $this->eventsUrl($organizerUpn) . '/' . rawurlencode($eventId);
        if ($hasAttendees) {
            [$status, $body] = $this->request('POST', $url . '/cancel', ['Comment' => $comment]);
            $ok = ($status === 202 || $status === 200);
        } else {
            [$status, $body] = $this->request('DELETE', $url, null);
            $ok = ($status === 204 || $status === 200);
        }
        if (!$ok) {
            $data = json_decode($body, true);
            throw new GraphCalendarException('cancelEvent failed (' . $status . '): ' . $this->errorText($data, $body));
        }
    }

    private function eventsUrl(string $userUpn): string
    {
        return 'https://graph.microsoft.com/v1.0/users/' . rawurlencode($userUpn) . '/events';
    }

    /** @param mixed $data */
    private function errorText($data, string $rawBody): string
    {
        if (is_array($data) && isset($data['error']['message'])) {
            return (string) $data['error']['message'];
        }
        return substr($rawBody, 0, 500);
    }

    private function getAccessToken(): string
    {
        $tokenUrl = "https://login.microsoftonline.com/{$this->tenantId}/oauth2/v2.0/token";
        [$status, $responseBody] = $this->rawRequest('POST', $tokenUrl, http_build_query([
            'client_id' => $this->clientId,
            'scope' => 'https://graph.microsoft.com/.default',
            'client_secret' => $this->clientSecret,
            'grant_type' => 'client_credentials',
        ]), ['Content-Type: application/x-www-form-urlencoded']);

        $data = json_decode($responseBody, true);
        if ($status !== 200 || !is_array($data) || !isset($data['access_token'])) {
            $err = is_array($data) ? ($data['error_description'] ?? $responseBody) : $responseBody;
            throw new GraphCalendarException("Token request failed ({$status}): {$err}");
        }
        return (string) $data['access_token'];
    }

    /**
     * @param array<string,mixed>|null $json
     * @return array{0:int,1:string}
     */
    private function request(string $method, string $url, ?array $json): array
    {
        $headers = ['Authorization: Bearer ' . $this->getAccessToken()];
        $body = null;
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $body = (string) json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return $this->rawRequest($method, $url, $body, $headers);
    }

    /** @return array{0:int,1:string} [http status, response body] */
    private function rawRequest(string $method, string $url, ?string $body, array $headers): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $responseBody = curl_exec($ch);
        if ($responseBody === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new GraphCalendarException("HTTP request failed: {$error}");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, (string) $responseBody];
    }
}
